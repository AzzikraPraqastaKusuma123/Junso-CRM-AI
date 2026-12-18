import { Head, useForm, usePage } from "@inertiajs/react";
import {
    CheckCircle2,
    ImagePlus,
    Lock,
    Send,
    ShieldCheck,
    Sparkles,
    X,
} from "lucide-react";
import type { ReactNode } from "react";
import { useMemo } from "react";

type FormField = {
    key: string;
    label: string;
    type:
        | "text"
        | "textarea"
        | "number"
        | "phone"
        | "select"
        | "checkbox"
        | "image";
    placeholder?: string;
    helper?: string;
    required?: boolean;
    options?: string[];
    system_map?: string | null;
};

type PublicFormProps = {
    form: {
        slug: string;
        title: string;
        description: string | null;
        thank_you_message: string | null;
        is_active: boolean;
        require_access_code: boolean;
        fields: FormField[];
    };
    flash?: {
        success?: string | null;
        error?: string | null;
    };
};

/**
 * Halaman publik terisolasi khusus anggota Affiliate JUNSO (`/f/{slug}`).
 * Tidak memuat menu, tombol login, ataupun data internal CRM demi keamanan penuh.
 */
export default function PublicAffiliateForm() {
    const { form: cfg, flash } = usePage<PublicFormProps>().props;

    const initialAnswers = useMemo(() => {
        const obj: Record<string, string | boolean> = {};
        cfg.fields.forEach((f) => {
            if (f.type !== "image") {
                obj[f.key] = f.type === "checkbox" ? false : "";
            }
        });
        return obj;
    }, [cfg.fields]);

    const form = useForm<{
        access_code: string;
        website_url: string;
        answers: Record<string, string | boolean>;
        files: Record<string, File[]>;
    }>({
        access_code: "",
        website_url: "",
        answers: initialAnswers,
        files: {},
    });

    const requiredFields = cfg.fields.filter((f) => f.required);
    const completedRequired = requiredFields.filter((f) => {
        if (f.type === "image") {
            return (form.data.files[f.key]?.length ?? 0) > 0;
        }
        const val = form.data.answers[f.key];
        if (f.type === "checkbox") return val === true;
        return String(val ?? "").trim() !== "";
    }).length;
    const progressPct =
        requiredFields.length > 0
            ? Math.round((completedRequired / requiredFields.length) * 100)
            : 100;

    const setAnswer = (key: string, value: string | boolean) => {
        form.setData("answers", {
            ...form.data.answers,
            [key]: value,
        });
    };

    const setFieldFiles = (key: string, nextFiles: File[]) => {
        form.setData("files", {
            ...form.data.files,
            [key]: nextFiles.slice(0, 3),
        });
    };

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post(`/f/${cfg.slug}`, {
            preserveScroll: true,
            forceFormData: true,
        });
    };

    const fieldError = (key: string): string | undefined => {
        const errs = form.errors as Record<string, string | undefined>;
        const nestedFileErr = Object.entries(errs).find(([k]) =>
            k.startsWith(`files.${key}.`),
        )?.[1];
        return errs[`answers.${key}`] ?? errs[`files.${key}`] ?? nestedFileErr;
    };

    const submittedSuccess = Boolean(flash?.success);

    return (
        <div className="min-h-screen bg-gradient-to-b from-[#09103A]/[0.06] via-[#F5F6FA] to-white px-3 py-6 text-[#101828] sm:px-6 sm:py-10">
            <Head title={`${cfg.title} · JUNSO Official`}>
                <meta name="robots" content="noindex, nofollow, noarchive" />
            </Head>

            <div className="mx-auto w-full max-w-2xl space-y-4">
                {/* Brand Header Card */}
                <header className="overflow-hidden rounded-3xl border border-[#09103A]/10 bg-white shadow-sm">
                    <div className="bg-gradient-to-r from-[#09103A] via-[#14225C] to-[#1E2E73] px-5 py-5 text-white sm:px-7 sm:py-6">
                        <div className="flex items-center justify-between gap-3">
                            <div className="flex items-center gap-3">
                                <img
                                    src="/icons/junso-app-icon.svg"
                                    alt="JUNSO Official"
                                    className="h-10 w-10 shrink-0 rounded-xl ring-1 ring-white/25"
                                />
                                <div>
                                    <p className="text-[11px] font-semibold tracking-[0.22em] text-white/75 uppercase">
                                        JUNSO OFFICIAL
                                    </p>
                                    <p className="text-xs text-white/90">
                                        Program Resmi Anggota Affiliate
                                    </p>
                                </div>
                            </div>
                            <span className="inline-flex shrink-0 items-center gap-1 rounded-full border border-white/20 bg-white/10 px-2.5 py-1 text-[11px] font-semibold text-white">
                                <ShieldCheck className="h-3.5 w-3.5 text-emerald-300" />
                                Terverifikasi
                            </span>
                        </div>
                    </div>

                    <div className="px-5 py-5 sm:px-7 sm:py-6">
                        <h1 className="text-xl font-bold tracking-tight text-[#09103A] sm:text-2xl">
                            {cfg.title}
                        </h1>
                        {cfg.description && (
                            <p className="mt-2.5 text-sm leading-relaxed whitespace-pre-line text-slate-600">
                                {cfg.description}
                            </p>
                        )}
                        <div className="mt-4 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-3.5 text-[11px] text-slate-500">
                            <span className="inline-flex items-center gap-1 rounded-full bg-slate-100 px-2.5 py-1 font-medium text-slate-700">
                                <Lock className="h-3 w-3 text-[#09103A]" />
                                Privasi terjaga · Khusus pendataan affiliate
                            </span>
                            <span className="inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2.5 py-1 font-medium text-emerald-800">
                                <Sparkles className="h-3 w-3" />
                                Pengisian cepat (±1 menit)
                            </span>
                        </div>
                    </div>
                </header>

                {/* Error Flash Banner */}
                {flash?.error && (
                    <div className="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm font-medium text-rose-800">
                        {flash.error}
                    </div>
                )}

                {/* Form Tertutup */}
                {!cfg.is_active ? (
                    <section className="rounded-3xl border border-slate-200 bg-white p-7 text-center shadow-sm sm:p-10">
                        <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-50 text-amber-700">
                            <Lock className="h-6 w-6" />
                        </div>
                        <h2 className="mt-4 text-lg font-bold text-slate-900">
                            Formulir Sedang Ditutup Sementara
                        </h2>
                        <p className="mx-auto mt-1.5 max-w-md text-sm text-slate-600">
                            Periode pendataan untuk formulir ini sedang ditutup
                            oleh tim JUNSO Official. Silakan hubungi admin
                            affiliate JUNSO di WhatsApp jika membutuhkan
                            bantuan.
                        </p>
                    </section>
                ) : submittedSuccess ? (
                    /* Konfirmasi Sukses */
                    <section className="rounded-3xl border border-emerald-200 bg-white p-7 text-center shadow-sm sm:p-10">
                        <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-emerald-50 text-emerald-600 ring-1 ring-emerald-200">
                            <CheckCircle2 className="h-8 w-8" />
                        </div>
                        <h2 className="mt-4 text-xl font-bold text-[#09103A]">
                            Data Berhasil Terkirim!
                        </h2>
                        <p className="mx-auto mt-2 max-w-md text-sm leading-relaxed text-slate-600">
                            {flash?.success}
                        </p>
                        <div className="mt-6">
                            <button
                                type="button"
                                onClick={() => window.location.reload()}
                                className="inline-flex h-10 items-center justify-center rounded-xl border border-slate-200 bg-slate-50 px-5 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                            >
                                Isi Formulir Lagi untuk Akun Lain
                            </button>
                        </div>
                    </section>
                ) : (
                    /* Formulir Pengisian Utama */
                    <form onSubmit={submit} className="space-y-3.5">
                        {/* Honeypot anti-bot (tersembunyi dari manusia) */}
                        <div
                            aria-hidden="true"
                            className="pointer-events-none fixed -left-[9999px] opacity-0"
                        >
                            <label htmlFor="website_url">Website</label>
                            <input
                                id="website_url"
                                name="website_url"
                                tabIndex={-1}
                                autoComplete="off"
                                value={form.data.website_url}
                                onChange={(e) =>
                                    form.setData("website_url", e.target.value)
                                }
                            />
                        </div>

                        {/* Progress Pengisian */}
                        {requiredFields.length > 0 && (
                            <div className="rounded-2xl border border-slate-200/80 bg-white px-4 py-3 shadow-xs sm:px-6">
                                <div className="flex items-center justify-between text-xs font-semibold text-slate-600">
                                    <span>Kelengkapan Data Wajib</span>
                                    <span className="tabular-nums text-[#09103A]">
                                        {completedRequired} /{" "}
                                        {requiredFields.length} ({progressPct}%)
                                    </span>
                                </div>
                                <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
                                    <div
                                        className="h-full rounded-full bg-[#09103A] transition-all duration-300"
                                        style={{ width: `${progressPct}%` }}
                                    />
                                </div>
                            </div>
                        )}

                        {/* Kode Undangan Khusus Anggota (Opsional) */}
                        {cfg.require_access_code && (
                            <div className="rounded-2xl border border-[#09103A]/20 bg-white p-5 shadow-xs sm:p-6">
                                <label className="flex items-center gap-1.5 text-sm font-semibold text-[#09103A]">
                                    <Lock className="h-4 w-4" />
                                    Kode Undangan Anggota Affiliate
                                    <span className="text-rose-600">*</span>
                                </label>
                                <p className="mt-1 text-xs text-slate-500">
                                    Masukkan kode resmi yang dibagikan tim JUNSO
                                    khusus anggota affiliate.
                                </p>
                                <input
                                    required
                                    type="text"
                                    value={form.data.access_code}
                                    onChange={(e) =>
                                        form.setData(
                                            "access_code",
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Masukkan kode undangan..."
                                    className="mt-3 h-11 w-full rounded-xl border border-slate-300 bg-slate-50/50 px-3.5 font-mono text-sm font-semibold tracking-wider text-slate-900 outline-none focus:border-[#09103A] focus:bg-white focus:ring-2 focus:ring-[#09103A]/15"
                                />
                                {form.errors.access_code && (
                                    <p className="mt-1.5 text-xs font-medium text-rose-600">
                                        {form.errors.access_code}
                                    </p>
                                )}
                            </div>
                        )}

                        {/* Pertanyaan Dinamis */}
                        {cfg.fields.map((field) => {
                            const err = fieldError(field.key);
                            const val = form.data.answers[field.key];

                            return (
                                <div
                                    key={field.key}
                                    className={`rounded-2xl border bg-white p-5 shadow-xs transition-colors sm:p-6 ${
                                        err
                                            ? "border-rose-300 ring-1 ring-rose-100"
                                            : "border-slate-200/80 focus-within:border-[#09103A]/40"
                                    }`}
                                >
                                    <label className="block text-sm font-semibold text-slate-900">
                                        {field.label}
                                        {field.required && (
                                            <span className="ml-1 text-rose-600">
                                                *
                                            </span>
                                        )}
                                    </label>
                                    {field.helper && (
                                        <p className="mt-1 text-xs text-slate-500">
                                            {field.helper}
                                        </p>
                                    )}

                                    <div className="mt-3">
                                        {field.type === "textarea" ? (
                                            <textarea
                                                rows={3}
                                                required={field.required}
                                                value={String(val ?? "")}
                                                onChange={(e) =>
                                                    setAnswer(
                                                        field.key,
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={
                                                    field.placeholder ||
                                                    "Tulis jawaban Kakak di sini..."
                                                }
                                                className="w-full rounded-xl border border-slate-300 bg-slate-50/40 px-3.5 py-2.5 text-sm text-slate-900 outline-none focus:border-[#09103A] focus:bg-white focus:ring-2 focus:ring-[#09103A]/15"
                                            />
                                        ) : field.type === "select" ? (
                                            <select
                                                required={field.required}
                                                value={String(val ?? "")}
                                                onChange={(e) =>
                                                    setAnswer(
                                                        field.key,
                                                        e.target.value,
                                                    )
                                                }
                                                className="h-11 w-full rounded-xl border border-slate-300 bg-slate-50/40 px-3.5 text-sm text-slate-900 outline-none focus:border-[#09103A] focus:bg-white focus:ring-2 focus:ring-[#09103A]/15"
                                            >
                                                <option value="">
                                                    -- Pilih salah satu --
                                                </option>
                                                {(field.options ?? []).map(
                                                    (opt) => (
                                                        <option
                                                            key={opt}
                                                            value={opt}
                                                        >
                                                            {opt}
                                                        </option>
                                                    ),
                                                )}
                                            </select>
                                        ) : field.type === "image" ? (
                                            <div className="space-y-2.5">
                                                <label className="flex cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border border-dashed border-slate-300 bg-slate-50/60 px-4 py-4 text-center transition-colors hover:border-[#09103A]/50 hover:bg-slate-50">
                                                    <ImagePlus className="h-5 w-5 text-[#09103A]" />
                                                    <span className="text-xs font-semibold text-[#09103A]">
                                                        {(form.data.files[
                                                            field.key
                                                        ]?.length ?? 0) > 0
                                                            ? `${form.data.files[field.key].length} gambar dipilih (maks 3)`
                                                            : "Pilih gambar dari galeri (maks 3)"}
                                                    </span>
                                                    <span className="text-[11px] text-slate-500">
                                                        JPG, PNG, WEBP, atau HEIC
                                                    </span>
                                                    <input
                                                        type="file"
                                                        multiple
                                                        accept="image/*,.heic,.heif"
                                                        required={
                                                            field.required &&
                                                            (form.data.files[
                                                                field.key
                                                            ]?.length ?? 0) ===
                                                                0
                                                        }
                                                        onChange={(e) => {
                                                            const picked =
                                                                Array.from(
                                                                    e.target
                                                                        .files ??
                                                                        [],
                                                                );
                                                            const merged = [
                                                                ...(form.data
                                                                    .files[
                                                                    field.key
                                                                ] ?? []),
                                                                ...picked,
                                                            ];
                                                            setFieldFiles(
                                                                field.key,
                                                                merged,
                                                            );
                                                        }}
                                                        className="sr-only"
                                                    />
                                                </label>
                                                {(form.data.files[field.key]
                                                    ?.length ?? 0) > 0 && (
                                                    <div className="flex flex-wrap gap-2">
                                                        {form.data.files[
                                                            field.key
                                                        ].map((f, idx) => (
                                                            <span
                                                                key={`${f.name}-${idx}`}
                                                                className="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs text-slate-700"
                                                            >
                                                                <span className="max-w-[160px] truncate">
                                                                    {f.name}
                                                                </span>
                                                                <button
                                                                    type="button"
                                                                    aria-label={`Hapus ${f.name}`}
                                                                    onClick={() =>
                                                                        setFieldFiles(
                                                                            field.key,
                                                                            (
                                                                                form
                                                                                    .data
                                                                                    .files[
                                                                                    field
                                                                                        .key
                                                                                ] ??
                                                                                []
                                                                            ).filter(
                                                                                (
                                                                                    _,
                                                                                    i,
                                                                                ) =>
                                                                                    i !==
                                                                                    idx,
                                                                            ),
                                                                        )
                                                                    }
                                                                    className="text-slate-400 hover:text-rose-600"
                                                                >
                                                                    <X className="h-3.5 w-3.5" />
                                                                </button>
                                                            </span>
                                                        ))}
                                                    </div>
                                                )}
                                            </div>
                                        ) : field.type === "checkbox" ? (
                                            <label className="flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 bg-slate-50/60 p-3.5 transition-colors hover:border-[#09103A]/30">
                                                <input
                                                    type="checkbox"
                                                    required={field.required}
                                                    checked={val === true}
                                                    onChange={(e) =>
                                                        setAnswer(
                                                            field.key,
                                                            e.target.checked,
                                                        )
                                                    }
                                                    className="mt-0.5 h-4 w-4 shrink-0 rounded accent-[#09103A]"
                                                />
                                                <span className="text-xs leading-relaxed font-medium text-slate-800 sm:text-sm">
                                                    {field.options?.[0] ||
                                                        field.helper ||
                                                        "Saya setuju data ini digunakan oleh JUNSO untuk keperluan program affiliate"}
                                                </span>
                                            </label>
                                        ) : (
                                            <input
                                                type={
                                                    field.type === "number"
                                                        ? "number"
                                                        : field.type === "phone"
                                                          ? "tel"
                                                          : "text"
                                                }
                                                inputMode={
                                                    field.type === "number"
                                                        ? "numeric"
                                                        : field.type === "phone"
                                                          ? "tel"
                                                          : "text"
                                                }
                                                min={
                                                    field.type === "number"
                                                        ? 12
                                                        : undefined
                                                }
                                                max={
                                                    field.type === "number"
                                                        ? 100
                                                        : undefined
                                                }
                                                required={field.required}
                                                value={String(val ?? "")}
                                                onChange={(e) =>
                                                    setAnswer(
                                                        field.key,
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={
                                                    field.placeholder ||
                                                    "Jawaban singkat"
                                                }
                                                className="h-11 w-full rounded-xl border border-slate-300 bg-slate-50/40 px-3.5 text-sm text-slate-900 outline-none focus:border-[#09103A] focus:bg-white focus:ring-2 focus:ring-[#09103A]/15"
                                            />
                                        )}
                                    </div>

                                    {err && (
                                        <p className="mt-1.5 text-xs font-medium text-rose-600">
                                            {err}
                                        </p>
                                    )}
                                </div>
                            );
                        })}

                        {/* Tombol Kirim */}
                        <div className="pt-1">
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="inline-flex h-12 w-full items-center justify-center gap-2 rounded-2xl bg-[#09103A] px-6 text-sm font-semibold text-white shadow-md transition-all hover:bg-[#14225C] active:scale-[0.99] disabled:opacity-60"
                            >
                                <Send className="h-4 w-4" />
                                {form.processing
                                    ? "Mengirim Data..."
                                    : "Kirim Data Affiliate JUNSO"}
                            </button>
                        </div>
                    </form>
                )}

                <footer className="pt-2 pb-6 text-center text-[11px] text-slate-400">
                    © {new Date().getFullYear()} JUNSO Official · Formulir
                    Eksklusif Anggota Affiliate
                </footer>
            </div>
        </div>
    );
}

PublicAffiliateForm.layout = (page: ReactNode) => page;
