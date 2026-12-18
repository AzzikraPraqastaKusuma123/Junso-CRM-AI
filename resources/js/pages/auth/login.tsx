import { Head, useForm, usePage } from "@inertiajs/react";
import {
    ArrowLeft,
    Eye,
    EyeOff,
    LifeBuoy,
    Lock,
    RefreshCw,
    Send,
    ShieldCheck,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type { SharedProps } from "@/types";

type LoginProps = SharedProps & {
    captchaUrl: string;
};

/** Gambar CAPTCHA diganti otomatis sebelum kodenya kedaluwarsa di server (10 menit). */
const CAPTCHA_REFRESH_MS = 8 * 60 * 1000;

/** Nomor acak untuk setiap gambar, supaya kode yang dicek selalu kode dari gambar yang sedang tampil. */
function newCaptchaId(): string {
    if (typeof crypto !== "undefined" && "randomUUID" in crypto) {
        return crypto.randomUUID();
    }
    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}

export default function Login() {
    usePage<LoginProps>();
    const [captchaId, setCaptchaId] = useState<string>(newCaptchaId);
    const captchaIssuedAt = useRef<number>(Date.now());
    const captchaSrc = `/auth/captcha?id=${encodeURIComponent(captchaId)}`;
    const captchaInputRef = useRef<HTMLInputElement | null>(null);
    const [showPassword, setShowPassword] = useState(false);

    const form = useForm({
        email: "",
        password: "",
        captcha: "",
        captcha_id: "",
        remember: true,
    });

    const reloadCaptcha = () => {
        captchaIssuedAt.current = Date.now();
        setCaptchaId(newCaptchaId());
        form.setData("captcha", "");
    };

    // Ganti gambar otomatis sebelum kedaluwarsa, juga saat kembali ke tab ini setelah lama ditinggal.
    useEffect(() => {
        const stale = () =>
            Date.now() - captchaIssuedAt.current > CAPTCHA_REFRESH_MS;
        const timer = window.setInterval(() => {
            if (stale() && !form.processing) reloadCaptcha();
        }, 30 * 1000);
        const onVisible = () => {
            if (document.visibilityState === "visible" && stale()) {
                reloadCaptcha();
            }
        };
        document.addEventListener("visibilitychange", onVisible);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener("visibilitychange", onVisible);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // "Lupa kata sandi? Hubungi Admin"
    const [helpOpen, setHelpOpen] = useState(false);
    const [helpSent, setHelpSent] = useState<string | null>(null);
    const [tooMany, setTooMany] = useState(false);
    const help = useForm({ email: "", contact: "", message: "", website: "" });

    const openHelp = () => {
        help.setData("email", form.data.email);
        setHelpSent(null);
        setTooMany(false);
        setHelpOpen(true);
    };

    const submitHelp = (e: React.FormEvent) => {
        e.preventDefault();
        setTooMany(false);
        help.post("/login/help", {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = (page.props as Partial<SharedProps>).flash;
                setHelpSent(
                    flash?.success ?? "Permintaan terkirim ke Administrator.",
                );
                setHelpOpen(false);
                help.reset();
            },
            onHttpException: (response) => {
                if (response.status === 429) {
                    setTooMany(true);
                    return false;
                }
            },
        });
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({ ...data, captcha_id: captchaId }));
        form.post("/login", {
            onError: (errs) => {
                // Kode sudah terpakai di server, jadi selalu ganti gambar baru.
                reloadCaptcha();
                if (errs.captcha) {
                    window.setTimeout(
                        () => captchaInputRef.current?.focus(),
                        50,
                    );
                }
            },
        });
    };

    return (
        <>
            <Head title="Login Aman" />
            <div className="flex min-h-screen items-center justify-center bg-surface-muted px-3 py-6 sm:px-4 sm:py-8">
                <div className="w-full max-w-md rounded-2xl border border-border-subtle bg-surface p-5 shadow-sm sm:p-8">
                    <div className="mb-6 flex flex-col items-center text-center">
                        <img
                            src="/icons/junso-app-icon.svg"
                            alt="Junso CRM"
                            className="mb-3 h-12 w-12 rounded-2xl shadow-md"
                        />
                        <h1 className="text-xl font-semibold tracking-tight text-text-primary">
                            Masuk ke Junso CRM
                        </h1>
                        <p className="mt-1 text-xs text-text-muted">
                            Akses sesuai akun Admin, Owner, atau Staf.
                        </p>
                    </div>

                    {helpSent && (
                        <div className="mb-4 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs leading-relaxed text-emerald-800">
                            {helpSent}
                        </div>
                    )}

                    {helpOpen ? (
                        <form onSubmit={submitHelp} className="space-y-4">
                            <div className="rounded-xl border border-border-subtle bg-surface-muted/65 p-3.5 text-xs leading-relaxed text-text-muted">
                                <p className="mb-1 flex items-center gap-1.5 font-semibold text-text-primary">
                                    <LifeBuoy className="h-3.5 w-3.5 text-navy" />
                                    Minta bantuan Administrator
                                </p>
                                Demi keamanan, kata sandi tidak direset
                                otomatis. Admin akan memeriksa permintaan ini,
                                mereset sandi Anda, lalu memberi tahu sandi
                                barunya.
                            </div>
                            <div>
                                <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                                    Email Akun
                                </label>
                                <input
                                    type="email"
                                    required
                                    autoFocus
                                    value={help.data.email}
                                    onChange={(e) =>
                                        help.setData("email", e.target.value)
                                    }
                                    placeholder="nama@junso.id"
                                    className="w-full rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 text-sm outline-none focus:border-navy"
                                />
                                {help.errors.email && (
                                    <p className="mt-1 text-xs text-rose-600">
                                        {help.errors.email}
                                    </p>
                                )}
                            </div>
                            <div>
                                <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                                    No. WhatsApp{" "}
                                    <span className="font-normal text-text-muted">
                                        (opsional, agar Admin bisa menghubungi)
                                    </span>
                                </label>
                                <input
                                    type="text"
                                    inputMode="tel"
                                    maxLength={120}
                                    value={help.data.contact}
                                    onChange={(e) =>
                                        help.setData("contact", e.target.value)
                                    }
                                    placeholder="08xx-xxxx-xxxx"
                                    className="w-full rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 text-sm outline-none focus:border-navy"
                                />
                            </div>
                            <div>
                                <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                                    Pesan untuk Admin{" "}
                                    <span className="font-normal text-text-muted">
                                        (opsional)
                                    </span>
                                </label>
                                <textarea
                                    rows={3}
                                    maxLength={500}
                                    value={help.data.message}
                                    onChange={(e) =>
                                        help.setData("message", e.target.value)
                                    }
                                    placeholder="Contoh: saya lupa sandi setelah ganti HP."
                                    className="w-full resize-none rounded-xl border border-border-subtle bg-surface px-3.5 py-2.5 text-sm outline-none focus:border-navy"
                                />
                            </div>
                            {/* Jebakan bot: disembunyikan dari manusia. */}
                            <input
                                type="text"
                                name="website"
                                tabIndex={-1}
                                autoComplete="off"
                                aria-hidden="true"
                                value={help.data.website}
                                onChange={(e) =>
                                    help.setData("website", e.target.value)
                                }
                                className="hidden"
                            />
                            {tooMany && (
                                <p className="text-xs text-rose-600">
                                    Terlalu banyak permintaan. Coba lagi
                                    beberapa menit lagi.
                                </p>
                            )}
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    onClick={() => setHelpOpen(false)}
                                    className="flex h-11 flex-1 items-center justify-center gap-1.5 rounded-lg border border-border-subtle text-sm font-medium text-text-primary hover:bg-surface-muted"
                                >
                                    <ArrowLeft className="h-4 w-4" />
                                    Kembali
                                </button>
                                <button
                                    type="submit"
                                    disabled={help.processing}
                                    className="flex h-11 flex-[2] items-center justify-center gap-2 rounded-lg bg-navy text-sm font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <Send className="h-4 w-4" />
                                    {help.processing
                                        ? "Mengirim..."
                                        : "Kirim ke Admin"}
                                </button>
                            </div>
                        </form>
                    ) : (
                        <>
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
                                            form.setData(
                                                "email",
                                                e.target.value,
                                            )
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
                                            type={
                                                showPassword
                                                    ? "text"
                                                    : "password"
                                            }
                                            required
                                            autoComplete="current-password"
                                            value={form.data.password}
                                            onChange={(e) =>
                                                form.setData(
                                                    "password",
                                                    e.target.value,
                                                )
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
                                        <label className="flex items-center gap-1.5 text-xs font-semibold text-text-primary">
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

                                    <div className="flex flex-col gap-2.5 sm:flex-row sm:items-center">
                                        <img
                                            key={captchaId}
                                            src={captchaSrc}
                                            alt="Kode CAPTCHA"
                                            className="h-[54px] w-full max-w-[176px] shrink-0 rounded-lg border border-border-subtle bg-surface object-contain"
                                        />
                                        <input
                                            ref={captchaInputRef}
                                            type="text"
                                            required
                                            maxLength={8}
                                            autoComplete="off"
                                            value={form.data.captcha}
                                            onChange={(e) =>
                                                form.setData(
                                                    "captcha",
                                                    e.target.value.toUpperCase(),
                                                )
                                            }
                                            placeholder="Ketik 5 kode"
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2.5 font-mono text-sm font-semibold tracking-widest uppercase outline-none focus:border-navy"
                                        />
                                    </div>
                                    {form.errors.captcha && (
                                        <p className="mt-1.5 text-xs font-medium text-danger">
                                            {form.errors.captcha}
                                        </p>
                                    )}
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <label className="flex items-center gap-2 text-xs text-text-muted">
                                        <input
                                            type="checkbox"
                                            checked={form.data.remember}
                                            onChange={(e) =>
                                                form.setData(
                                                    "remember",
                                                    e.target.checked,
                                                )
                                            }
                                            className="h-4 w-4 rounded accent-navy"
                                        />
                                        Tetap masuk di perangkat ini
                                    </label>
                                    <button
                                        type="button"
                                        onClick={openHelp}
                                        className="text-xs font-semibold text-navy hover:underline"
                                    >
                                        Lupa kata sandi?
                                    </button>
                                </div>

                                <button
                                    type="submit"
                                    disabled={form.processing}
                                    className="flex w-full items-center justify-center gap-2 h-11 rounded-lg bg-navy text-sm font-medium text-white shadow-xs transition-colors hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <Lock className="h-4 w-4" />
                                    {form.processing
                                        ? "Memverifikasi..."
                                        : "Masuk"}
                                </button>
                            </form>

                            <p className="mt-4 text-center text-[11px] leading-relaxed text-text-muted">
                                Setelah masuk, Anda otomatis diarahkan ke ruang
                                kerja sesuai akun Anda.{" "}
                                <button
                                    type="button"
                                    onClick={openHelp}
                                    className="font-semibold text-navy hover:underline"
                                >
                                    Lupa kata sandi? Hubungi Admin
                                </button>
                            </p>
                        </>
                    )}
                </div>
            </div>
        </>
    );
}
