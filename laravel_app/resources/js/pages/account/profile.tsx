import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AccountNav from '@/components/account/account-nav';
import SectionHeader from '@/components/store/section-header';
import { StoreButton } from '@/components/store/store-button';
import {
    destroy as destroyProfile,
    update as updateProfile,
} from '@/routes/profile';
import { send } from '@/routes/verification';
import type { StoreSharedProps } from '@/types/shop';

const container = 'mx-auto w-full max-w-4xl px-4 md:px-6';
const field =
    'mt-1 w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy';
const labelClass =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';

type Props = {
    mustVerifyEmail: boolean;
    status?: string;
};

export default function AccountProfile({ mustVerifyEmail, status }: Props) {
    const { auth } = usePage<StoreSharedProps>().props;
    const [confirmDelete, setConfirmDelete] = useState(false);

    const form = useForm({
        name: auth.user?.name ?? '',
        email: auth.user?.email ?? '',
    });

    const deleteForm = useForm({ password: '' });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.patch(updateProfile().url, { preserveScroll: true });
    };

    const deleteAccount = (event: React.FormEvent) => {
        event.preventDefault();
        deleteForm.delete(destroyProfile().url, { preserveScroll: true });
    };

    return (
        <>
            <Head title="Profil Saya" />

            <section className={`${container} py-12 md:py-16`}>
                <SectionHeader eyebrow="Akun" title="Profil Saya" />
                <div className="mt-8">
                    <AccountNav />
                </div>

                <form onSubmit={submit} className="mt-8 max-w-lg space-y-5">
                    <div>
                        <label className={labelClass}>Nama</label>
                        <input
                            type="text"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            className={field}
                            required
                        />
                        {form.errors.name && (
                            <p className="mt-1 text-xs text-red-600">
                                {form.errors.name}
                            </p>
                        )}
                    </div>

                    <div>
                        <label className={labelClass}>Email</label>
                        <input
                            type="email"
                            value={form.data.email}
                            onChange={(e) =>
                                form.setData('email', e.target.value)
                            }
                            className={field}
                            required
                        />
                        {form.errors.email && (
                            <p className="mt-1 text-xs text-red-600">
                                {form.errors.email}
                            </p>
                        )}
                    </div>

                    {mustVerifyEmail &&
                        auth.user?.email_verified_at === null && (
                            <p className="text-sm text-text-muted">
                                Email Anda belum terverifikasi.{' '}
                                <Link
                                    href={send()}
                                    as="button"
                                    className="text-navy underline underline-offset-4"
                                >
                                    Kirim ulang tautan verifikasi
                                </Link>
                                .
                                {status === 'verification-link-sent' && (
                                    <span className="mt-1 block text-green-600">
                                        Tautan verifikasi baru telah dikirim.
                                    </span>
                                )}
                            </p>
                        )}

                    <StoreButton type="submit" disabled={form.processing}>
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </StoreButton>
                </form>

                {/* Hapus akun */}
                <div className="mt-16 max-w-lg border-t border-border-subtle pt-8">
                    <p className="text-[12px] font-medium tracking-[0.14em] text-red-600 uppercase">
                        Hapus Akun
                    </p>
                    <p className="mt-2 text-sm text-text-muted">
                        Menghapus akun bersifat permanen. Seluruh data Anda akan
                        dihapus dan tidak bisa dikembalikan.
                    </p>
                    {!confirmDelete ? (
                        <button
                            type="button"
                            onClick={() => setConfirmDelete(true)}
                            className="mt-4 text-[12px] font-medium tracking-[0.12em] text-red-600 uppercase hover:underline"
                        >
                            Hapus akun saya
                        </button>
                    ) : (
                        <form
                            onSubmit={deleteAccount}
                            className="mt-4 space-y-3"
                        >
                            <div>
                                <label className={labelClass}>
                                    Konfirmasi dengan password Anda
                                </label>
                                <input
                                    type="password"
                                    value={deleteForm.data.password}
                                    onChange={(e) =>
                                        deleteForm.setData(
                                            'password',
                                            e.target.value,
                                        )
                                    }
                                    className={field}
                                    autoComplete="current-password"
                                    required
                                />
                                {deleteForm.errors.password && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {deleteForm.errors.password}
                                    </p>
                                )}
                            </div>
                            <div className="flex items-center gap-3">
                                <button
                                    type="submit"
                                    disabled={deleteForm.processing}
                                    className="border border-red-600 px-5 py-2 text-[12px] font-medium tracking-[0.12em] text-red-600 uppercase transition-colors hover:bg-red-600 hover:text-white"
                                >
                                    {deleteForm.processing
                                        ? 'Menghapus…'
                                        : 'Ya, hapus permanen'}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setConfirmDelete(false)}
                                    className="text-[12px] font-medium tracking-[0.12em] text-text-muted uppercase hover:text-navy"
                                >
                                    Batal
                                </button>
                            </div>
                        </form>
                    )}
                </div>
            </section>
        </>
    );
}
