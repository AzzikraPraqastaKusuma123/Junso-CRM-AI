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
            <div className="flex min-h-screen items-center justify-center bg-surface-muted px-4">
                <div className="w-full max-w-md border border-border-subtle bg-surface p-8">
                    <div className="mb-8 text-center">
                        <p className="font-display text-3xl font-semibold tracking-[0.22em] text-navy uppercase">
                            JUNSO
                        </p>
                        <p className="mt-1 text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                            Omnichannel CRM & AI Hub
                        </p>
                    </div>

                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label className="mb-1.5 block text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase">
                                Email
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
                                className="w-full border border-border-subtle bg-surface px-3 py-2.5 text-sm outline-none focus:border-navy"
                            />
                            {form.errors.email && (
                                <p className="mt-1 text-xs text-danger">
                                    {form.errors.email}
                                </p>
                            )}
                        </div>

                        <div>
                            <label className="mb-1.5 block text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase">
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
                                className="w-full border border-border-subtle bg-surface px-3 py-2.5 text-sm outline-none focus:border-navy"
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
                                className="accent-navy"
                            />
                            Tetap masuk di perangkat ini
                        </label>

                        <button
                            type="submit"
                            disabled={form.processing}
                            className="w-full bg-navy py-3 text-xs font-medium tracking-[0.16em] text-white uppercase transition-colors hover:bg-navy-hover disabled:opacity-60"
                        >
                            {form.processing ? 'Memproses...' : 'Masuk ke Hub'}
                        </button>
                    </form>
                </div>
            </div>
        </>
    );
}
