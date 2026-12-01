import { Head, useForm } from '@inertiajs/react';

export default function Login() {
    const form = useForm({
        email: '',
        password: '',
        remember: true,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/login');
    };

    return (
        <>
            <Head title="Masuk" />
            <div className="flex min-h-screen items-center justify-center bg-surface-muted px-4 py-8">
                <div className="w-full max-w-md rounded-2xl border border-border-subtle bg-surface p-7 shadow-sm sm:p-8">
                    <div className="mb-7 flex flex-col items-center text-center">
                        <img
                            src="/icons/junso-app-icon.svg"
                            alt="Junso CRM"
                            className="mb-3 h-12 w-12 rounded-xl shadow-sm"
                        />
                        <h1 className="text-xl font-bold tracking-tight text-text-primary">
                            Junso Omnichannel & CRM
                        </h1>
                        <p className="mt-1 text-xs text-text-muted">
                            Website junso.id · Shopee · TikTok Shop
                        </p>
                    </div>

                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                                Email Admin
                            </label>
                            <input
                                type="email"
                                required
                                autoFocus
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData('email', e.target.value)
                                }
                                placeholder="admin@junso.id"
                                className="w-full rounded-lg border border-border-subtle bg-surface px-3.5 py-2.5 text-sm outline-none transition-colors focus:border-navy"
                            />
                            {form.errors.email && (
                                <p className="mt-1 text-xs text-danger">
                                    {form.errors.email}
                                </p>
                            )}
                        </div>

                        <div>
                            <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                                Kata Sandi
                            </label>
                            <input
                                type="password"
                                required
                                value={form.data.password}
                                onChange={(e) =>
                                    form.setData('password', e.target.value)
                                }
                                placeholder="••••••••"
                                className="w-full rounded-lg border border-border-subtle bg-surface px-3.5 py-2.5 text-sm outline-none transition-colors focus:border-navy"
                            />
                            {form.errors.password && (
                                <p className="mt-1 text-xs text-danger">
                                    {form.errors.password}
                                </p>
                            )}
                        </div>

                        <label className="flex items-center gap-2 text-xs text-text-muted">
                            <input
                                type="checkbox"
                                checked={form.data.remember}
                                onChange={(e) =>
                                    form.setData('remember', e.target.checked)
                                }
                                className="h-4 w-4 rounded accent-navy"
                            />
                            Tetap masuk di perangkat ini
                        </label>

                        <button
                            type="submit"
                            disabled={form.processing}
                            className="w-full rounded-lg bg-navy py-3 text-sm font-semibold text-white transition-colors hover:bg-navy-hover disabled:opacity-60"
                        >
                            {form.processing ? 'Memproses...' : 'Masuk ke Dasbor'}
                        </button>
                    </form>
                </div>
            </div>
        </>
    );
}
