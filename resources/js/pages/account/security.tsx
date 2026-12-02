import { Head, useForm, usePage } from '@inertiajs/react';
import { KeyRound, ShieldCheck } from 'lucide-react';
import { SectionCard } from '@/components/ui';
import { formatDateTime } from '@/lib/format';
import type { SharedProps } from '@/types';

type SecurityProps = SharedProps & {
    profile: {
        name: string;
        email: string;
        role_label: string;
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

    const form = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.put('/account/password', {
            onSuccess: () => form.reset(),
        });
    };

    return (
        <>
            <Head title="Keamanan Akun" />

            <div className="space-y-6">
                <div>
                    <h1 className="text-xl font-bold tracking-tight text-text-primary sm:text-2xl">
                        Keamanan Akun
                    </h1>
                </div>

                <div className="grid gap-6 lg:grid-cols-12">
                    <SectionCard
                        title="Profil Akun"
                        className="lg:col-span-5"
                    >
                        <dl className="space-y-3 text-xs">
                            <div>
                                <dt className="text-text-muted">Nama Akun</dt>
                                <dd className="mt-0.5 text-sm font-bold text-text-primary">
                                    {profile.name}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-text-muted">Email</dt>
                                <dd className="font-mono font-medium">
                                    {profile.email}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-text-muted">Role Akses</dt>
                                <dd className="mt-1">
                                    <span className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1 text-[11px] font-bold text-white">
                                        <ShieldCheck className="h-3.5 w-3.5" />
                                        {profile.role_label}
                                    </span>
                                </dd>
                            </div>
                            <div>
                                <dt className="text-text-muted">
                                    Login Terakhir
                                </dt>
                                <dd className="tabular-nums font-medium">
                                    {formatDateTime(profile.last_login_at)}
                                    {profile.last_login_ip
                                        ? ` (IP ${profile.last_login_ip})`
                                        : ''}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-text-muted">
                                    Sandi Terakhir Diubah
                                </dt>
                                <dd className="tabular-nums font-medium">
                                    {formatDateTime(
                                        profile.password_changed_at,
                                    )}
                                </dd>
                            </div>
                        </dl>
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

                            <div className="grid gap-4 sm:grid-cols-2">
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
                                className="inline-flex items-center gap-2 rounded-xl bg-navy px-5 py-2.5 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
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
                                            <span className="font-bold text-text-primary uppercase">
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
