import { Head, useForm, usePage } from '@inertiajs/react';
import { Camera, KeyRound, Save, ShieldCheck, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import {
    AVATAR_PRESETS,
    type AvatarPresetKey,
    RolePersonAvatar,
} from '@/components/owner-note-widgets';
import { SectionCard } from '@/components/ui';
import { formatDateTime } from '@/lib/format';
import type { SharedProps } from '@/types';

type SecurityProps = SharedProps & {
    profile: {
        id: number;
        name: string;
        email: string;
        role: 'administrator' | 'owner' | 'karyawan';
        role_label: string;
        avatar_url: string | null;
        avatar_preset: string;
        last_login_at: string | null;
        last_login_ip: string | null;
        password_changed_at: string | null;
    };
    myLogs: Array<{
        id: number;
        event: string;
        ip_address: string | null;
        note: string | null;
        created_at: string | null;
    }>;
};

export default function AccountSecurity() {
    const { profile, myLogs } = usePage<SecurityProps>().props;
    const fileInputRef = useRef<HTMLInputElement>(null);
    const [photoPreview, setPhotoPreview] = useState<string | null>(
        profile.avatar_url,
    );

    const profileForm = useForm<{
        name: string;
        avatar_preset: AvatarPresetKey;
        avatar: File | null;
        remove_avatar: boolean;
    }>({
        name: profile.name,
        avatar_preset: (profile.avatar_preset ||
            (profile.role === 'owner'
                ? 'owner_female'
                : 'staff_casual')) as AvatarPresetKey,
        avatar: null,
        remove_avatar: false,
    });

    const form = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const handlePickPhoto = (file: File | null) => {
        if (!file) return;
        profileForm.setData((prev) => ({
            ...prev,
            avatar: file,
            remove_avatar: false,
        }));
        setPhotoPreview(URL.createObjectURL(file));
    };

    const handleClearPhoto = () => {
        profileForm.setData((prev) => ({
            ...prev,
            avatar: null,
            remove_avatar: true,
        }));
        setPhotoPreview(null);
        if (fileInputRef.current) {
            fileInputRef.current.value = '';
        }
    };

    const submitProfile = (e: React.FormEvent) => {
        e.preventDefault();
        profileForm.post('/account/profile', {
            forceFormData: true,
            preserveScroll: true,
        });
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put('/account/password', {
            onSuccess: () => form.reset(),
        });
    };

    return (
        <>
            <Head title="Profil Akun" />

            <div className="space-y-3.5">
                <div>
                    <h1 className="text-xl font-semibold tracking-tight text-text-primary sm:text-2xl">
                        Profil Akun
                    </h1>
                </div>

                <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-12">
                    <SectionCard
                        title="Profil Saya"
                        subtitle="Ubah nama tampilan, foto profil, atau pilih karakter avatar"
                        className="lg:col-span-5"
                    >
                        <form onSubmit={submitProfile} className="space-y-4">
                            <div className="flex flex-wrap items-center gap-3.5 rounded-2xl border border-border-subtle bg-surface-muted/40 p-3.5">
                                <RolePersonAvatar
                                    variant={
                                        profile.role === 'owner'
                                            ? 'owner'
                                            : 'karyawan'
                                    }
                                    avatarUrl={photoPreview}
                                    preset={profileForm.data.avatar_preset}
                                    size="lg"
                                />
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
                                            'name',
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-sm outline-none focus:border-navy"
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
                                    onChange={(e) =>
                                        handlePickPhoto(
                                            e.target.files?.[0] ?? null,
                                        )
                                    }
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
                                <div className="grid grid-cols-3 gap-2">
                                    {AVATAR_PRESETS.map((opt) => {
                                        const selected =
                                            profileForm.data.avatar_preset ===
                                            opt.key;
                                        return (
                                            <button
                                                key={opt.key}
                                                type="button"
                                                onClick={() =>
                                                    profileForm.setData(
                                                        'avatar_preset',
                                                        opt.key,
                                                    )
                                                }
                                                className={`flex flex-col items-center gap-1.5 rounded-xl border p-2 text-center transition-all ${
                                                    selected
                                                        ? 'border-navy bg-indigo-50/70 ring-1 ring-navy'
                                                        : 'border-border-subtle hover:border-navy/40'
                                                }`}
                                            >
                                                <RolePersonAvatar
                                                    variant={
                                                        opt.key.startsWith(
                                                            'owner',
                                                        )
                                                            ? 'owner'
                                                            : 'karyawan'
                                                    }
                                                    preset={opt.key}
                                                    size="md"
                                                />
                                                <span className="line-clamp-1 text-[11px] font-semibold text-text-primary">
                                                    {opt.label}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle pt-3 text-[11px] text-text-muted">
                                <span>
                                    Login:{' '}
                                    {formatDateTime(profile.last_login_at)}
                                </span>
                                <button
                                    type="submit"
                                    disabled={profileForm.processing}
                                    className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <Save className="h-3.5 w-3.5" />
                                    {profileForm.processing
                                        ? 'Menyimpan...'
                                        : 'Simpan Profil'}
                                </button>
                            </div>
                        </form>
                    </SectionCard>

                    <SectionCard
                        title="Perbarui Kata Sandi"
                        subtitle="Gunakan minimal 8 karakter dengan kombinasi huruf dan angka"
                        className="lg:col-span-7"
                    >
                        <form onSubmit={submit} className="space-y-4">
                            <div>
                                <label className="mb-1.5 block text-xs font-semibold">
                                    Kata Sandi Saat Ini
                                </label>
                                <input
                                    type="password"
                                    required
                                    value={form.data.current_password}
                                    onChange={(e) =>
                                        form.setData(
                                            'current_password',
                                            e.target.value,
                                        )
                                    }
                                    className="w-full rounded-xl border border-border-subtle px-3.5 py-2.5 text-sm outline-none focus:border-navy"
                                />
                                {form.errors.current_password && (
                                    <p className="mt-1 text-xs text-danger">
                                        {form.errors.current_password}
                                    </p>
                                )}
                            </div>

                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div>
                                    <label className="mb-1.5 block text-xs font-semibold">
                                        Kata Sandi Baru
                                    </label>
                                    <input
                                        type="password"
                                        required
                                        value={form.data.password}
                                        onChange={(e) =>
                                            form.setData(
                                                'password',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Min. 8 huruf + angka"
                                        className="w-full rounded-xl border border-border-subtle px-3.5 py-2.5 text-sm outline-none focus:border-navy"
                                    />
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
                                    <input
                                        type="password"
                                        required
                                        value={form.data.password_confirmation}
                                        onChange={(e) =>
                                            form.setData(
                                                'password_confirmation',
                                                e.target.value,
                                            )
                                        }
                                        className="w-full rounded-xl border border-border-subtle px-3.5 py-2.5 text-sm outline-none focus:border-navy"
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
                                {myLogs.map((log) => (
                                    <div
                                        key={log.id}
                                        className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="font-semibold text-text-primary uppercase">
                                                {log.event}
                                            </span>
                                            <span className="tabular-nums text-[11px] text-text-muted">
                                                {formatDateTime(log.created_at)}
                                            </span>
                                        </div>
                                        <p className="mt-1 font-mono text-[11px] text-text-muted">
                                            IP: {log.ip_address || '—'}
                                        </p>
                                        {log.note && (
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                {log.note}
                                            </p>
                                        )}
                                    </div>
                                ))}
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
                                        {myLogs.map((log) => (
                                            <tr key={log.id}>
                                                <td className="tabular-nums py-2.5 pr-3 text-text-muted">
                                                    {formatDateTime(
                                                        log.created_at,
                                                    )}
                                                </td>
                                                <td className="px-2 py-2.5 font-semibold text-text-primary uppercase">
                                                    {log.event}
                                                </td>
                                                <td className="px-2 py-2.5 font-mono text-[11px] text-text-muted">
                                                    {log.ip_address || '—'}
                                                </td>
                                                <td className="py-2.5 pl-2 text-text-muted">
                                                    {log.note || '—'}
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
