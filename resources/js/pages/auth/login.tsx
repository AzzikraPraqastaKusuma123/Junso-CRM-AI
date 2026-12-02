import { Head, useForm, usePage } from '@inertiajs/react';
import { Eye, EyeOff, Lock, RefreshCw, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import type { SharedProps } from '@/types';

type LoginProps = SharedProps & {
    captchaUrl: string;
};

export default function Login() {
    const { captchaUrl } = usePage<LoginProps>().props;
    const [captchaSrc, setCaptchaSrc] = useState<string>(captchaUrl);
    const [showPassword, setShowPassword] = useState(false);

    const form = useForm({
        email: '',
        password: '',
        captcha: '',
        remember: true,
    });

    const reloadCaptcha = () => {
        setCaptchaSrc(`/auth/captcha?t=${Date.now()}`);
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post('/login', {
            onError: () => {
                form.setData('captcha', '');
                reloadCaptcha();
            },
        });
    };

    return (
        <>
            <Head title="Login Aman" />
            <div className="flex min-h-screen items-center justify-center bg-surface-muted px-4 py-8">
                <div className="w-full max-w-md rounded-2xl border border-border-subtle bg-surface p-7 shadow-[0_14px_40px_rgba(91,76,228,0.09)] sm:p-8">
                    <div className="mb-6 flex flex-col items-center text-center">
                        <img
                            src="/icons/junso-app-icon.svg"
                            alt="Junso CRM"
                            className="mb-3 h-12 w-12 rounded-2xl shadow-md"
                        />
                        <h1 className="text-xl font-bold tracking-tight text-text-primary">
                            Masuk ke Junso CRM
                        </h1>
                        <p className="mt-1 text-xs text-text-muted">
                            Kelola pesanan, stok gudang, penjualan, dan tugas tim
                            dalam satu tempat.
                        </p>
                    </div>

                    <form onSubmit={submit} className="space-y-4">
                        <div>
                            <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                                Email Akun
                            </label>
                            <input
                                type="email"
                                required
                                autoFocus
                                autoComplete="username"
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData('email', e.target.value)
                                }
                                placeholder="nama@junso.id"
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 text-sm outline-none transition-colors focus:border-navy"
                            />
                            {form.errors.email && (
                                <p className="mt-1 text-xs font-medium text-danger">
                                    {form.errors.email}
                                </p>
                            )}
                        </div>

                        <div>
                            <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                                Kata Sandi
                            </label>
                            <div className="relative">
                                <input
                                    type={showPassword ? 'text' : 'password'}
                                    required
                                    autoComplete="current-password"
                                    value={form.data.password}
                                    onChange={(e) =>
                                        form.setData('password', e.target.value)
                                    }
                                    placeholder="••••••••"
                                    className="w-full rounded-xl border border-border-subtle bg-surface py-2.5 pr-10 pl-3.5 text-sm outline-none transition-colors focus:border-navy"
                                />
                                <button
                                    type="button"
                                    onClick={() =>
                                        setShowPassword((prev) => !prev)
                                    }
                                    aria-label="Lihat atau sembunyikan kata sandi"
                                    className="absolute top-1/2 right-3 -translate-y-1/2 text-text-muted hover:text-navy"
                                >
                                    {showPassword ? (
                                        <EyeOff className="h-4 w-4" />
                                    ) : (
                                        <Eye className="h-4 w-4" />
                                    )}
                                </button>
                            </div>
                            {form.errors.password && (
                                <p className="mt-1 text-xs font-medium text-danger">
                                    {form.errors.password}
                                </p>
                            )}
                        </div>

                        {/* Verifikasi CAPTCHA Gambar Lokal */}
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/65 p-3.5">
                            <div className="mb-2 flex items-center justify-between">
                                <label className="flex items-center gap-1.5 text-xs font-bold text-text-primary">
                                    <ShieldCheck className="h-3.5 w-3.5 text-navy" />
                                    Kode Keamanan CAPTCHA
                                </label>
                                <button
                                    type="button"
                                    onClick={reloadCaptcha}
                                    className="inline-flex items-center gap-1 rounded-lg px-2 py-1 text-[11px] font-semibold text-navy hover:bg-navy/10"
                                >
                                    <RefreshCw className="h-3 w-3" />
                                    Ganti Kode
                                </button>
                            </div>

                            <div className="flex items-center gap-2.5">
                                <img
                                    src={captchaSrc}
                                    alt="Kode CAPTCHA"
                                    className="h-[54px] w-[176px] shrink-0 rounded-lg border border-border-subtle bg-surface object-contain"
                                />
                                <input
                                    type="text"
                                    required
                                    maxLength={8}
                                    autoComplete="off"
                                    value={form.data.captcha}
                                    onChange={(e) =>
                                        form.setData(
                                            'captcha',
                                            e.target.value.toUpperCase(),
                                        )
                                    }
                                    placeholder="Ketik 5 kode"
                                    className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2.5 font-mono text-sm font-bold tracking-widest uppercase outline-none focus:border-navy"
                                />
                            </div>
                            {form.errors.captcha && (
                                <p className="mt-1.5 text-xs font-medium text-danger">
                                    {form.errors.captcha}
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
                            className="flex w-full items-center justify-center gap-2 rounded-xl bg-navy py-3 text-sm font-bold text-white shadow-[0_6px_18px_rgba(91,76,228,0.28)] transition-colors hover:bg-navy-hover disabled:opacity-60"
                        >
                            <Lock className="h-4 w-4" />
                            {form.processing
                                ? 'Memverifikasi...'
                                : 'Masuk Aman'}
                        </button>
                    </form>

                    <p className="mt-4 text-center text-[11px] leading-relaxed text-text-muted">
                        Setelah masuk, Anda otomatis diarahkan ke ruang kerja
                        sesuai akun Anda. Hubungi Administrator bila lupa kata
                        sandi.
                    </p>
                </div>
            </div>
        </>
    );
}
