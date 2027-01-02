import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    Camera,
    Check,
    KeyRound,
    Laptop,
    LogOut,
    Save,
    ShieldCheck,
    Sparkles,
    Trash2,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { PetFaceIcon } from "@/components/attendance/pet-face-icon";
import { useConfirmDialog } from "@/components/confirm-dialog";
import {
    AVATAR_PRESETS,
    type AvatarPresetKey,
    RolePersonAvatar,
} from "@/components/owner-note-widgets";
import { PasswordInput } from "@/components/password-input";
import { SectionCard } from "@/components/ui";
import { formatDateTime, humanAuditEvent } from "@/lib/format";
import {
    evaluatePasswordStrength,
    generateStrongPassword,
} from "@/lib/password-strength";
import type { SharedProps } from "@/types";

type SecurityProps = SharedProps & {
    profile: {
        id: number;
        name: string;
        email: string;
        role: "administrator" | "owner" | "karyawan";
        role_label: string;
        avatar_url: string | null;
        avatar_preset: string;
        last_login_at: string | null;
        last_login_ip: string | null;
        password_changed_at: string | null;
    };
    passwordPolicy?: {
        min_length: number;
        requires_symbols: boolean;
        requires_mixed_case: boolean;
    };
    passwordHealth?: {
        score: number;
        label: string;
        needs_rotation: boolean;
        warnings: string[];
    };
    activeSessions?: Array<{
        id: string;
        ip_address: string | null;
        user_agent: string;
        last_activity_at: string;
        is_current: boolean;
    }>;
    myLogs: Array<{
        id: number;
        event: string;
        ip_address: string | null;
        note: string | null;
        created_at: string | null;
    }>;
};

export default function AccountSecurity() {
    const {
        auth,
        profile,
        passwordPolicy,
        passwordHealth,
        activeSessions = [],
        myLogs,
    } = usePage<SecurityProps>().props;
    const petBadge = auth.user?.pet_badge ?? null;
    const isAdmin = profile.role === "administrator";
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [photoPreview, setPhotoPreview] = useState<string | null>(
        profile.avatar_url,
    );
    const [revokingSessions, setRevokingSessions] = useState(false);
    const confirmDialog = useConfirmDialog();

    const profileForm = useForm<{
        name: string;
        avatar_preset: AvatarPresetKey;
        avatar: File | null;
        remove_avatar: boolean;
    }>({
        name: profile.name,
        avatar_preset: (profile.avatar_preset ||
            (profile.role === "owner"
                ? "owner_female"
                : profile.role === "administrator"
                  ? "admin_ops"
                  : "staff_casual")) as AvatarPresetKey,
        avatar: null,
        remove_avatar: false,
    });

    useEffect(() => {
        if (profileForm.data.avatar === null && !profileForm.data.remove_avatar) {
            setPhotoPreview(profile.avatar_url);
        }
    }, [profile.avatar_url, profileForm.data.avatar, profileForm.data.remove_avatar]);

    const form = useForm({
        current_password: "",
        password: "",
        password_confirmation: "",
    });

    const handlePickPhoto = (file: File | null) => {
        if (!file) return;
        profileForm.setData((prev) => ({
            ...prev,
            avatar: file,
            remove_avatar: false,
        }));
        setPhotoPreview((prev) => {
            if (prev?.startsWith("blob:")) {
                URL.revokeObjectURL(prev);
            }
            return URL.createObjectURL(file);
        });
    };

    const handleClearPhoto = () => {
        profileForm.setData((prev) => ({
            ...prev,
            avatar: null,
            remove_avatar: true,
        }));
        setPhotoPreview((prev) => {
            if (prev?.startsWith("blob:")) {
                URL.revokeObjectURL(prev);
            }
            return null;
        });
        if (fileInputRef.current) {
            fileInputRef.current.value = "";
        }
    };

    const handleSelectPreset = (key: AvatarPresetKey) => {
        profileForm.setData((prev) => ({
            ...prev,
            avatar_preset: key,
            avatar: null,
            remove_avatar: true,
        }));
        setPhotoPreview((prev) => {
            if (prev?.startsWith("blob:")) {
                URL.revokeObjectURL(prev);
            }
            return null;
        });
        if (fileInputRef.current) {
            fileInputRef.current.value = "";
        }
    };

    const avatarDirty =
        profileForm.data.avatar !== null ||
        (profileForm.data.remove_avatar && Boolean(profile.avatar_url)) ||
        profileForm.data.avatar_preset !== profile.avatar_preset ||
        profileForm.data.name.trim() !== profile.name.trim();

    const submitProfile = (e: React.FormEvent) => {
        e.preventDefault();
        profileForm.post("/account/profile", {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: (page) => {
                const updatedUrl =
                    (
                        page.props as {
                            profile?: { avatar_url?: string | null };
                        }
                    ).profile?.avatar_url ?? null;
                setPhotoPreview((prev) => {
                    if (prev?.startsWith("blob:")) {
                        URL.revokeObjectURL(prev);
                    }
                    return updatedUrl;
                });
                profileForm.setData((prev) => ({
                    ...prev,
                    avatar: null,
                    remove_avatar: false,
                }));
                if (fileInputRef.current) {
                    fileInputRef.current.value = "";
                }
            },
        });
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put("/account/password", {
            onSuccess: () => form.reset(),
        });
    };

    return (
        <>
            <Head title="Profil Akun" />
            {confirmDialog.dialog}

            <div className="space-y-4 sm:space-y-6">
                <div className="junso-page-header pb-1">
                    <h1 className="text-[18px] leading-[1.25] font-semibold tracking-[-0.02em] text-text-primary sm:text-[21px]">
                        Profil Akun
                    </h1>
                </div>

                <div className="grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-12 lg:gap-6">
                    <SectionCard
                        title="Profil Saya"
                        subtitle="Ubah nama tampilan, foto profil, atau pilih karakter avatar"
                        className="lg:col-span-5"
                    >
                        <form onSubmit={submitProfile} className="space-y-4">
                            <div className="flex flex-wrap items-center gap-3.5 rounded-lg border border-border-subtle bg-surface-muted/50 p-4">
                                <div className="relative inline-flex shrink-0">
                                    <RolePersonAvatar
                                        variant={
                                            profile.role === "owner"
                                                ? "owner"
                                                : profile.role ===
                                                    "administrator"
                                                  ? "admin"
                                                  : "karyawan"
                                        }
                                        avatarUrl={photoPreview}
                                        preset={profileForm.data.avatar_preset}
                                        size="lg"
                                    />
                                    {petBadge && (
                                        <PetFaceIcon
                                            species={petBadge.species}
                                            accessory={petBadge.accessory}
                                            size={24}
                                            title={`Teman Kerja: ${petBadge.pet_name} (${petBadge.species_label})`}
                                            className="absolute -right-1.5 -bottom-1 ring-2 ring-surface"
                                        />
                                    )}
                                </div>
                                <div className="min-w-0 flex-1 space-y-1.5">
                                    <p className="truncate text-sm font-semibold text-text-primary">
                                        {profileForm.data.name || profile.name}
                                    </p>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="inline-flex items-center gap-1 rounded-lg bg-navy px-2 py-0.5 text-[11px] font-semibold text-white">
                                            <ShieldCheck className="h-3 w-3" />
                                            {profile.role_label}
                                        </span>
                                        <span className="truncate font-mono text-[11px] text-text-muted">
                                            {profile.email}
                                        </span>
                                    </div>
                                    {petBadge && (
                                        <Link
                                            href="/absensi"
                                            className="inline-flex items-center gap-1.5 text-[11.5px] font-medium text-navy hover:underline"
                                        >
                                            Teman Kerja: {petBadge.pet_name} ({petBadge.species_label})
                                        </Link>
                                    )}
                                </div>
                            </div>

                            <div>
                                <label className="mb-1.5 block text-xs font-semibold">
                                    Nama Tampilan Akun
                                </label>
                                <input
                                    type="text"
                                    required
                                    value={profileForm.data.name}
                                    onChange={(e) =>
                                        profileForm.setData(
                                            "name",
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-sm outline-none focus:border-navy"
                                />
                                {profileForm.errors.name && (
                                    <p className="mt-1 text-xs text-danger">
                                        {profileForm.errors.name}
                                    </p>
                                )}
                            </div>

                            <div>
                                <label className="mb-1.5 block text-xs font-semibold">
                                    Foto Profil (Opsional)
                                </label>
                                <input
                                    ref={fileInputRef}
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    onChange={(e) => {
                                        handlePickPhoto(
                                            e.target.files?.[0] ?? null,
                                        );
                                        e.target.value = "";
                                    }}
                                    className="hidden"
                                />
                                <div className="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={() =>
                                            fileInputRef.current?.click()
                                        }
                                        className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                                    >
                                        <Camera className="h-3.5 w-3.5" />
                                        Unggah Foto
                                    </button>
                                    {photoPreview && (
                                        <button
                                            type="button"
                                            onClick={handleClearPhoto}
                                            className="inline-flex items-center gap-1 rounded-xl border border-rose-200 px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50"
                                        >
                                            <Trash2 className="h-3.5 w-3.5" />
                                            Pakai Avatar Karakter
                                        </button>
                                    )}
                                </div>
                                {profileForm.errors.avatar && (
                                    <p className="mt-1 text-xs text-danger">
                                        {profileForm.errors.avatar}
                                    </p>
                                )}
                            </div>

                            <div>
                                <label className="mb-2 block text-xs font-semibold">
                                    Pilih Karakter Avatar
                                </label>
                                <div className="grid grid-cols-2 gap-2 min-[380px]:grid-cols-3">
                                    {AVATAR_PRESETS.map((opt) => {
                                        const selected =
                                            !photoPreview &&
                                            profileForm.data.avatar_preset ===
                                                opt.key;
                                        return (
                                            <button
                                                key={opt.key}
                                                type="button"
                                                aria-pressed={selected}
                                                onClick={() =>
                                                    handleSelectPreset(opt.key)
                                                }
                                                className={`relative flex cursor-pointer flex-col items-center gap-1.5 rounded-xl border p-2 text-center transition-all ${
                                                    selected
                                                        ? "border-navy bg-indigo-50/70 ring-1 ring-navy"
                                                        : "border-border-subtle hover:border-navy/40"
                                                }`}
                                            >
                                                {selected && (
                                                    <span
                                                        aria-hidden
                                                        className="absolute top-1.5 right-1.5 inline-flex h-4 w-4 items-center justify-center rounded-full bg-navy text-white"
                                                    >
                                                        <Check className="h-2.5 w-2.5" />
                                                    </span>
                                                )}
                                                <RolePersonAvatar
                                                    variant={
                                                        opt.key.startsWith(
                                                            "owner",
                                                        )
                                                            ? "owner"
                                                            : opt.key ===
                                                                "admin_ops"
                                                              ? "admin"
                                                              : "karyawan"
                                                    }
                                                    preset={opt.key}
                                                    size="md"
                                                />
                                                <span className="line-clamp-2 text-center text-[11px] leading-tight font-semibold text-text-primary">
                                                    {opt.label}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                                {avatarDirty && (
                                    <p className="mt-2 text-xs font-medium text-navy">
                                        Perubahan avatar belum disimpan. Tekan Simpan Profil untuk menerapkan.
                                    </p>
                                )}
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle pt-3 text-[11px] text-text-muted">
                                <span>
                                    Login:{" "}
                                    {formatDateTime(profile.last_login_at)}
                                </span>
                                <button
                                    type="submit"
                                    disabled={profileForm.processing}
                                    className="inline-flex min-h-[44px] items-center justify-center gap-1.5 rounded-lg bg-navy px-4 text-[13.5px] font-medium text-white hover:bg-navy-hover disabled:opacity-60 sm:min-h-0 sm:h-9 sm:px-3.5 sm:text-[13px]"
                                >
                                    <Save className="h-3.5 w-3.5" />
                                    {profileForm.processing
                                        ? "Menyimpan..."
                                        : "Simpan Profil"}
                                </button>
                            </div>
                        </form>
                    </SectionCard>

                    <SectionCard
                        title="Perbarui Kata Sandi"
                        subtitle={
                            isAdmin
                                ? `Standar Administrator: minimal ${passwordPolicy?.min_length ?? 12} karakter (huruf besar, kecil, angka, dan simbol)`
                                : `Gunakan minimal ${passwordPolicy?.min_length ?? 8} karakter dengan kombinasi huruf dan angka`
                        }
                        className="lg:col-span-7"
                    >
                        {passwordHealth?.needs_rotation && (
                            <div className="mb-4 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs text-amber-900">
                                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                                <div>
                                    <p className="font-semibold">
                                        {passwordHealth.warnings[0] ??
                                            "Sandi akun perlu diperbarui."}
                                    </p>
                                    <p className="mt-0.5 text-[11px] text-amber-800">
                                        Ganti kata sandi secara berkala untuk melindungi akses penuh akun {profile.role_label}.
                                    </p>
                                </div>
                            </div>
                        )}
                        <form onSubmit={submit} className="space-y-4">
                            <div>
                                <label className="mb-1.5 block text-xs font-semibold">
                                    Kata Sandi Saat Ini
                                </label>
                                <PasswordInput
                                    required
                                    value={form.data.current_password}
                                    onChange={(e) =>
                                        form.setData(
                                            "current_password",
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-lg border border-border-subtle px-3.5 py-2.5 text-sm outline-none focus:border-navy"
                                />
                                {form.errors.current_password && (
                                    <p className="mt-1 text-xs text-danger">
                                        {form.errors.current_password}
                                    </p>
                                )}
                            </div>

                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <div className="mb-1.5 flex items-center justify-between gap-2">
                                        <label className="block text-xs font-semibold">
                                            Kata Sandi Baru
                                        </label>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                const gen =
                                                    generateStrongPassword(
                                                        isAdmin ? 16 : 12,
                                                    );
                                                form.setData((prev) => ({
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
                                        value={form.data.password}
                                        onChange={(e) =>
                                            form.setData(
                                                "password",
                                                e.target.value,
                                            )
                                        }
                                        placeholder={
                                            isAdmin
                                                ? "Min. 12 huruf besar/kecil + angka + simbol"
                                                : "Min. 8 huruf + angka"
                                        }
                                        className="w-full rounded-lg border border-border-subtle px-3.5 py-2.5 text-sm outline-none focus:border-navy"
                                    />
                                    {form.data.password.length > 0 && (() => {
                                        const st = evaluatePasswordStrength(
                                            form.data.password,
                                            isAdmin,
                                        );
                                        return (
                                            <div className="mt-1.5 space-y-1">
                                                <div className="flex items-center justify-between text-[11px]">
                                                    <span className="text-text-muted">
                                                        Kekuatan:{" "}
                                                        <strong
                                                            className={
                                                                st.ok
                                                                    ? "text-emerald-700"
                                                                    : "text-amber-700"
                                                            }
                                                        >
                                                            {st.label}
                                                        </strong>
                                                    </span>
                                                    {st.hints.length > 0 && (
                                                        <span className="text-text-muted">
                                                            Kurang:{" "}
                                                            {st.hints.join(
                                                                ", ",
                                                            )}
                                                        </span>
                                                    )}
                                                </div>
                                                <div className="grid grid-cols-4 gap-1">
                                                    {[1, 2, 3, 4].map((n) => (
                                                        <span
                                                            key={n}
                                                            className={`h-1 rounded-full ${
                                                                st.score >= n
                                                                    ? st.ok
                                                                        ? "bg-emerald-500"
                                                                        : "bg-amber-500"
                                                                    : "bg-border-subtle"
                                                            }`}
                                                        />
                                                    ))}
                                                </div>
                                            </div>
                                        );
                                    })()}
                                    {form.errors.password && (
                                        <p className="mt-1 text-xs text-danger">
                                            {form.errors.password}
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <label className="mb-1.5 block text-xs font-semibold">
                                        Konfirmasi Kata Sandi Baru
                                    </label>
                                    <PasswordInput
                                        required
                                        value={form.data.password_confirmation}
                                        onChange={(e) =>
                                            form.setData(
                                                "password_confirmation",
                                                e.target.value,
                                            )
                                        }
                                        className="w-full rounded-lg border border-border-subtle px-3.5 py-2.5 text-sm outline-none focus:border-navy"
                                    />
                                </div>
                            </div>

                            <button
                                type="submit"
                                disabled={form.processing}
                                className="inline-flex items-center gap-2 rounded-xl bg-navy px-5 py-2.5 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <KeyRound className="h-3.5 w-3.5" />
                                Simpan Kata Sandi Baru
                            </button>
                        </form>
                    </SectionCard>
                </div>

                <SectionCard
                    title="Perangkat dan Sesi Login Aktif"
                    subtitle="Kelola perangkat yang sedang terhubung dengan akun Anda"
                    action={
                        activeSessions.length > 1 ? (
                            <button
                                type="button"
                                disabled={revokingSessions}
                                onClick={async () => {
                                    const ok = await confirmDialog.ask({
                                        title: "Keluarkan Semua Perangkat Lain",
                                        message:
                                            "Seluruh sesi login aktif selain perangkat ini akan langsung dikeluarkan dan wajib masuk ulang.",
                                        confirmLabel: "Keluarkan Sekarang",
                                        danger: true,
                                    });
                                    if (!ok) return;
                                    router.post(
                                        "/account/sessions/revoke-others",
                                        {},
                                        {
                                            preserveScroll: true,
                                            onStart: () =>
                                                setRevokingSessions(true),
                                            onFinish: () =>
                                                setRevokingSessions(false),
                                        },
                                    );
                                }}
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-rose-200 bg-rose-50 px-3 text-[11px] font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-50"
                            >
                                <LogOut className="h-3.5 w-3.5" />
                                {revokingSessions
                                    ? "Mengeluarkan..."
                                    : "Keluarkan Perangkat Lain"}
                            </button>
                        ) : null
                    }
                >
                    {activeSessions.length === 0 ? (
                        <p className="py-4 text-xs text-text-muted">
                            Hanya sesi aktif saat ini yang berjalan.
                        </p>
                    ) : (
                        <ul className="divide-y divide-border-subtle text-xs">
                            {activeSessions.map((s) => (
                                <li
                                    key={s.id}
                                    className="flex flex-wrap items-center justify-between gap-2 py-2.5"
                                >
                                    <div className="flex min-w-0 items-center gap-2.5">
                                        <Laptop className="h-4 w-4 shrink-0 text-navy" />
                                        <div className="min-w-0">
                                            <p className="truncate font-semibold text-text-primary">
                                                IP {s.ip_address || "—"}
                                                {s.is_current && (
                                                    <span className="ml-2 rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700">
                                                        Perangkat Ini
                                                    </span>
                                                )}
                                            </p>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {s.user_agent || "Browser"}
                                            </p>
                                        </div>
                                    </div>
                                    <span className="tabular-nums text-[11px] text-text-muted">
                                        Aktif: {formatDateTime(s.last_activity_at)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>

                <SectionCard
                    title="Riwayat Login Akun Anda"
                    subtitle="15 catatan aktivitas otentikasi terbaru"
                >
                    {myLogs.length === 0 ? (
                        <p className="py-6 text-center text-xs text-text-muted">
                            Belum ada riwayat aktivitas login.
                        </p>
                    ) : (
                        <>
                            <div className="space-y-2 md:hidden">
                                {myLogs.map((log) => {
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
                                            <p className="mt-1 font-mono text-[11px] text-text-muted">
                                                IP: {log.ip_address || "—"}
                                            </p>
                                            {log.note && (
                                                <p className="mt-0.5 text-[11px] text-text-muted">
                                                    {log.note}
                                                </p>
                                            )}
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
                                                Aktivitas
                                            </th>
                                            <th className="px-2 py-2">
                                                IP Address
                                            </th>
                                            <th className="py-2 pl-2">
                                                Catatan
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {myLogs.map((log) => {
                                            const ev = humanAuditEvent(log.event);
                                            return (
                                                <tr key={log.id}>
                                                    <td className="tabular-nums py-2.5 pr-3 text-text-muted">
                                                        {formatDateTime(
                                                            log.created_at,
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
        </>
    );
}
