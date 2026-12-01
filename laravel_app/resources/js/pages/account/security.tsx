import { Head, useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { update as updatePassword } from '@/actions/App/Http/Controllers/Settings/SecurityController';
import AccountNav from '@/components/account/account-nav';
import ManageTwoFactor from '@/components/manage-two-factor';
import SectionHeader from '@/components/store/section-header';
import { StoreButton } from '@/components/store/store-button';

const container = 'mx-auto w-full max-w-4xl px-4 md:px-6';
const field =
    'mt-1 w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy';
const labelClass =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';

type Props = {
    passwordRules: string;
    canManageTwoFactor: boolean;
    requiresConfirmation?: boolean;
    twoFactorEnabled?: boolean;
};

export default function AccountSecurity({
    canManageTwoFactor,
    requiresConfirmation,
    twoFactorEnabled,
}: Props) {
    const passwordRef = useRef<HTMLInputElement>(null);
    const currentRef = useRef<HTMLInputElement>(null);

    const form = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.put(updatePassword().url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
            onError: (errors) => {
                if (errors.password) {
                    passwordRef.current?.focus();
                }

                if (errors.current_password) {
                    currentRef.current?.focus();
                }
            },
        });
    };

    return (
        <>
            <Head title="Keamanan" />

            <section className={`${container} py-12 md:py-16`}>
                <SectionHeader eyebrow="Akun" title="Keamanan" />
                <div className="mt-8">
                    <AccountNav />
                </div>

                {/* Ganti password */}
                <form onSubmit={submit} className="mt-8 max-w-lg space-y-5">
                    <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                        Ubah Password
                    </p>

                    <div>
                        <label className={labelClass}>Password Saat Ini</label>
                        <input
                            ref={currentRef}
                            type="password"
                            value={form.data.current_password}
                            onChange={(e) =>
                                form.setData('current_password', e.target.value)
                            }
                            className={field}
                            autoComplete="current-password"
                        />
                        {form.errors.current_password && (
                            <p className="mt-1 text-xs text-red-600">
                                {form.errors.current_password}
                            </p>
                        )}
                    </div>

                    <div>
                        <label className={labelClass}>Password Baru</label>
                        <input
                            ref={passwordRef}
                            type="password"
                            value={form.data.password}
                            onChange={(e) =>
                                form.setData('password', e.target.value)
                            }
                            className={field}
                            autoComplete="new-password"
                        />
                        {form.errors.password && (
                            <p className="mt-1 text-xs text-red-600">
                                {form.errors.password}
                            </p>
                        )}
                    </div>

                    <div>
                        <label className={labelClass}>
                            Konfirmasi Password Baru
                        </label>
                        <input
                            type="password"
                            value={form.data.password_confirmation}
                            onChange={(e) =>
                                form.setData(
                                    'password_confirmation',
                                    e.target.value,
                                )
                            }
                            className={field}
                            autoComplete="new-password"
                        />
                    </div>

                    <StoreButton type="submit" disabled={form.processing}>
                        {form.processing ? 'Menyimpan…' : 'Simpan Password'}
                    </StoreButton>
                </form>

                {/* 2FA */}
                {canManageTwoFactor && (
                    <div className="mt-16 max-w-2xl border-t border-border-subtle pt-8">
                        <ManageTwoFactor
                            canManageTwoFactor={canManageTwoFactor}
                            requiresConfirmation={requiresConfirmation ?? false}
                            twoFactorEnabled={twoFactorEnabled ?? false}
                        />
                    </div>
                )}
            </section>
        </>
    );
}
