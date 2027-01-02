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
import { useEffect, useMemo, useState } from "react";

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
        <div className="min-h-dvh bg-surface-muted px-4 py-6 text-text-primary sm:px-6 sm:py-10">
            <Head title={`${cfg.title} · JUNSO Official`}>
                <meta name="robots" content="noindex, nofollow, noarchive" />
            </Head>

            <div className="mx-auto w-full max-w-2xl space-y-4">
                {/* Brand Header Card */}
                <header className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
                    <div className="bg-navy px-5 py-4 text-white sm:px-6 sm:py-5">
                        <div className="flex items-center justify-between gap-3">
                            <div className="flex items-center gap-3">
                                <img
                                    src="/icons/junso-app-icon.svg"
                                    alt="JUNSO Official"
                                    className="h-9 w-9 shrink-0 rounded-lg ring-1 ring-white/20"
                                />
                                <div>
                                    <p className="text-[11px] font-semibold tracking-[0.16em] text-white/75 uppercase">
                                        JUNSO OFFICIAL
                                    </p>
                                    <p className="text-[12px] text-white/90">
                                        Program Resmi Anggota Affiliate
                                    </p>
                                </div>
                            </div>
                            <span className="inline-flex shrink-0 items-center gap-1.5 rounded-md border border-white/20 bg-white/10 px-2.5 py-1 text-[11px] font-medium text-white">
                                <ShieldCheck className="h-3.5 w-3.5 text-emerald-300" />
                                Terverifikasi
                            </span>
                        </div>
                    </div>

                    <div className="px-5 py-5 sm:px-6 sm:py-6">
                        <h1 className="text-[22px] leading-snug font-semibold tracking-[-0.02em] text-text-primary sm:text-[24px]">
                            {cfg.title}
                        </h1>
                        {cfg.description && (
                            <p className="junso-prose mt-2 text-[14px] leading-relaxed whitespace-pre-line text-text-secondary">
                                {cfg.description}
                            </p>
                        )}
                        <div className="mt-4 flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-border-subtle pt-3.5 text-[12px] text-text-muted">
                            <span className="inline-flex items-center gap-1.5 font-medium text-text-secondary">
                                <Lock className="h-3.5 w-3.5 text-navy" />
                                Privasi terjaga · Khusus pendataan affiliate
                            </span>
                            <span className="inline-flex items-center gap-1.5 font-medium text-success">
                                <Sparkles className="h-3.5 w-3.5" />
                                Pengisian cepat (±1 menit)
                            </span>
                        </div>
                    </div>
                </header>

                {/* Error Flash Banner */}
                {flash?.error && (
                    <div className="rounded-[10px] border border-rose-200 bg-rose-50 px-4 py-3 text-[13px] font-medium text-danger">
                        {flash.error}
                    </div>
                )}

                {/* Form Tertutup */}
                {!cfg.is_active ? (
                    <section className="rounded-[10px] border border-border-subtle bg-surface p-6 text-center sm:p-10">
                        <div className="mx-auto flex h-11 w-11 items-center justify-center rounded-lg border border-amber-200 bg-[#FFFBEB] text-amber-800">
                            <Lock className="h-5 w-5" />
                        </div>
                        <h2 className="mt-4 text-[18px] font-semibold text-text-primary">
                            Formulir Sedang Ditutup Sementara
                        </h2>
                        <p className="mx-auto mt-1.5 max-w-md text-[14px] leading-relaxed text-text-secondary">
                            Periode pendataan untuk formulir ini sedang ditutup
                            oleh tim JUNSO Official. Silakan hubungi admin
                            affiliate JUNSO di WhatsApp jika membutuhkan
                            bantuan.
                        </p>
                    </section>
                ) : submittedSuccess ? (
                    /* Konfirmasi Sukses */
                    <section className="rounded-[10px] border border-emerald-200 bg-surface p-6 text-center sm:p-10">
                        <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-lg border border-emerald-200 bg-emerald-50 text-success">
                            <CheckCircle2 className="h-6 w-6" />
                        </div>
                        <h2 className="mt-4 text-[20px] font-semibold text-text-primary">
                            Data Berhasil Terkirim!
                        </h2>
                        <p className="mx-auto mt-2 max-w-md text-[14px] leading-relaxed text-text-secondary">
                            {flash?.success}
                        </p>
                        <div className="mt-6">
                            <button
                                type="button"
                                onClick={() => window.location.reload()}
                                className="inline-flex h-11 items-center justify-center rounded-lg border border-border-subtle bg-surface px-5 text-[14px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-10"
                            >
                                Isi Formulir Lagi untuk Akun Lain
                            </button>
                        </div>
                    </section>
                ) : (
                    /* Formulir Pengisian Utama */
                    <form onSubmit={submit} className="space-y-4">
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
                            <div className="rounded-[10px] border border-border-subtle bg-surface px-4 py-3.5 sm:px-6">
                                <div className="flex items-center justify-between text-[13px] font-medium text-text-secondary">
                                    <span>Kelengkapan Data Wajib</span>
                                    <span className="font-semibold text-navy tabular-nums">
                                        {completedRequired} /{" "}
                                        {requiredFields.length} ({progressPct}%)
                                    </span>
                                </div>
                                <div className="mt-2 h-1.5 w-full overflow-hidden rounded-full bg-surface-muted">
                                    <div
                                        className="h-full rounded-full bg-navy transition-all duration-200"
                                        style={{ width: `${progressPct}%` }}
                                    />
                                </div>
                            </div>
                        )}

                        {/* Kode Undangan Khusus Anggota (Opsional) */}
                        {cfg.require_access_code && (
                            <div className="rounded-[10px] border border-navy/25 bg-surface p-5 sm:p-6">
                                <label
                                    htmlFor="affiliate-access-code"
                                    className="flex items-center gap-1.5 text-[14px] font-medium text-text-primary"
                                >
                                    <Lock className="h-4 w-4 text-navy" />
                                    Kode Undangan Anggota Affiliate
                                    <span className="text-danger">*</span>
                                </label>
                                <p className="mt-1 text-[13px] text-text-muted">
                                    Masukkan kode resmi yang dibagikan tim JUNSO
                                    khusus anggota affiliate.
                                </p>
                                <input
                                    id="affiliate-access-code"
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
                                    className="mt-3 h-11 w-full rounded-lg border border-border-subtle bg-surface px-3.5 font-mono text-[14px] font-semibold tracking-wider text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-10"
                                />
                                {form.errors.access_code && (
                                    <p className="mt-1.5 text-xs font-medium text-danger">
                                        {form.errors.access_code}
                                    </p>
                                )}
                            </div>
                        )}

                        {/* Pertanyaan Dinamis */}
                        {cfg.fields.map((field) => {
                            const err = fieldError(field.key);
                            const val = form.data.answers[field.key];
                            const inputId = `affiliate-field-${field.key}`;

                            return (
                                <div
                                    key={field.key}
                                    className={`rounded-[10px] border bg-surface p-5 transition-colors duration-150 sm:p-6 ${
                                        err
                                            ? "border-rose-300 ring-1 ring-rose-100"
                                            : "border-border-subtle focus-within:border-navy/40"
                                    }`}
                                >
                                    <label
                                        htmlFor={
                                            field.type === "checkbox" ||
                                            field.type === "image"
                                                ? undefined
                                                : inputId
                                        }
                                        className="block text-[14px] font-medium text-text-primary"
                                    >
                                        {field.label}
                                        {field.required && (
                                            <span className="ml-1 text-danger">
                                                *
                                            </span>
                                        )}
                                    </label>
                                    {field.helper && (
                                        <p className="mt-1 text-[13px] text-text-muted">
                                            {field.helper}
                                        </p>
                                    )}

                                    <div className="mt-3">
                                        {field.type === "textarea" ? (
                                            <textarea
                                                id={inputId}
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
                                                className="w-full rounded-lg border border-border-subtle bg-surface px-3.5 py-2.5 text-[14px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10"
                                            />
                                        ) : field.type === "select" ? (
                                            <select
                                                id={inputId}
                                                required={field.required}
                                                value={String(val ?? "")}
                                                onChange={(e) =>
                                                    setAnswer(
                                                        field.key,
                                                        e.target.value,
                                                    )
                                                }
                                                className="h-11 w-full rounded-lg border border-border-subtle bg-surface px-3.5 text-[14px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-10"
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
                                                <label className="flex cursor-pointer flex-col items-center justify-center gap-1.5 rounded-lg border border-dashed border-border-subtle bg-surface-muted/50 px-4 py-5 text-center transition-colors duration-150 hover:border-navy/50 hover:bg-surface-muted">
                                                    <ImagePlus className="h-5 w-5 text-navy" />
                                                    <span className="text-[13px] font-medium text-navy">
                                                        {(form.data.files[
                                                            field.key
                                                        ]?.length ?? 0) > 0
                                                            ? `${form.data.files[field.key].length} gambar dipilih (maks 3)`
                                                            : "Pilih gambar dari galeri (maks 3)"}
                                                    </span>
                                                    <span className="text-[12px] text-text-muted">
                                                        JPG, PNG, WEBP, atau HEIC · maks 10 MB per file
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
                                                            e.target.value = "";
                                                        }}
                                                        className="sr-only"
                                                    />
                                                </label>
                                                {(form.data.files[field.key]
                                                    ?.length ?? 0) > 0 && (
                                                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                                        {form.data.files[
                                                            field.key
                                                        ].map((f, idx) => (
                                                            <AffiliateFileThumb
                                                                key={`${f.name}-${f.size}-${idx}`}
                                                                file={f}
                                                                onRemove={() =>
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
                                                            />
                                                        ))}
                                                    </div>
                                                )}
                                            </div>
                                        ) : field.type === "checkbox" ? (
                                            <label className="flex cursor-pointer items-start gap-3 rounded-lg border border-border-subtle bg-surface-muted/50 p-3.5 transition-colors duration-150 hover:border-navy/30">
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
                                                    className="mt-0.5 h-4 w-4 shrink-0 rounded accent-navy"
                                                />
                                                <span className="text-[13px] leading-relaxed font-medium text-text-primary sm:text-[14px]">
                                                    {field.options?.[0] ||
                                                        field.helper ||
                                                        "Saya setuju data ini digunakan oleh JUNSO untuk keperluan program affiliate"}
                                                </span>
                                            </label>
                                        ) : (
                                            <input
                                                id={inputId}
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
                                                    field.type === "number" &&
                                                    field.system_map === "age"
                                                        ? 12
                                                        : undefined
                                                }
                                                max={
                                                    field.type === "number" &&
                                                    field.system_map === "age"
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
                                                className="h-11 w-full rounded-lg border border-border-subtle bg-surface px-3.5 text-[14px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-10"
                                            />
                                        )}
                                    </div>

                                    {err && (
                                        <p className="mt-1.5 text-xs font-medium text-danger">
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
                                className="inline-flex h-12 w-full items-center justify-center gap-2 rounded-lg bg-navy px-6 text-[14px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60"
                            >
                                <Send className="h-4 w-4" />
                                {form.processing
                                    ? "Mengirim Data..."
                                    : "Kirim Data Affiliate JUNSO"}
                            </button>
                        </div>
                    </form>
                )}

                <footer className="pt-2 pb-6 text-center text-[12px] text-text-muted">
                    © {new Date().getFullYear()} JUNSO Official · Formulir
                    Eksklusif Anggota Affiliate
                </footer>
            </div>
        </div>
    );
}

PublicAffiliateForm.layout = (page: ReactNode) => page;

function AffiliateFileThumb({
    file,
    onRemove,
}: {
    file: File;
    onRemove: () => void;
}) {
    const [previewUrl, setPreviewUrl] = useState<string | null>(null);

    useEffect(() => {
        if (!file.type.startsWith("image/")) {
            setPreviewUrl(null);
            return;
        }
        const url = URL.createObjectURL(file);
        setPreviewUrl(url);
        return () => URL.revokeObjectURL(url);
    }, [file]);

    const sizeLabel =
        file.size >= 1024 * 1024
            ? `${(file.size / (1024 * 1024)).toFixed(1)} MB`
            : `${Math.max(1, Math.round(file.size / 1024))} KB`;

    return (
        <div className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/60 p-2 text-xs text-text-primary">
            {previewUrl ? (
                <img
                    src={previewUrl}
                    alt={file.name}
                    className="h-10 w-10 shrink-0 rounded-md border border-border-subtle object-cover"
                />
            ) : (
                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-md border border-border-subtle bg-surface text-text-muted">
                    <ImagePlus className="h-4 w-4" />
                </span>
            )}
            <div className="min-w-0 flex-1">
                <p className="truncate font-medium text-text-primary">
                    {file.name}
                </p>
                <p className="text-[11px] text-text-muted tabular-nums">
                    {sizeLabel}
                </p>
            </div>
            <button
                type="button"
                aria-label={`Hapus ${file.name}`}
                onClick={onRemove}
                className="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-text-muted hover:bg-rose-50 hover:text-danger"
            >
                <X className="h-4 w-4" />
            </button>
        </div>
    );
}
