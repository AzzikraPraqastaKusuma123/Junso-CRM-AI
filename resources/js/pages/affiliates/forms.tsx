import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    ArrowDown,
    ArrowLeft,
    ArrowUp,
    Check,
    Copy,
    ExternalLink,
    Lock,
    Pencil,
    Plus,
    Save,
    Trash2,
    X,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { btn, PageHeader, SectionCard } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import type { SharedProps } from "@/types";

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

type AffiliateFormItem = {
    id: number;
    slug: string;
    public_url: string;
    title: string;
    description: string | null;
    thank_you_message: string | null;
    is_active: boolean;
    require_access_code: boolean;
    access_code: string | null;
    fields: FormField[];
    submissions_count: number;
    updated_at: string | null;
};

type Props = SharedProps & {
    canManage: boolean;
    /** Hapus formulir khusus Owner dan Administrator. */
    canDelete: boolean;
    forms: AffiliateFormItem[];
    totalSubmissions: number;
    publicFormHostConfigured: boolean;
    serverTime: string;
};

const FIELD_TYPE_LABELS: Record<FormField["type"], string> = {
    text: "Teks Singkat",
    textarea: "Paragraf Panjang",
    number: "Angka",
    phone: "Nomor WhatsApp / HP",
    select: "Dropdown Pilihan",
    checkbox: "Kotak Centang (Persetujuan)",
    image: "Gambar / SS, maks 3",
};

export default function AffiliateFormsPage() {
    const initial = usePage<Props>().props;
    const { canManage, canDelete } = initial;

    const [forms, setForms] = useState<AffiliateFormItem[]>(initial.forms);
    const [totalSubmissions, setTotalSubmissions] = useState(
        initial.totalSubmissions,
    );
    const [serverTime, setServerTime] = useState(initial.serverTime);
    const [selectedEditorFormId, setSelectedEditorFormId] = useState<number>(
        initial.forms[0]?.id ?? 0,
    );
    const [copiedSlug, setCopiedSlug] = useState<string | null>(null);
    const [showCreateForm, setShowCreateForm] = useState(false);
    const [busyFormId, setBusyFormId] = useState<number | null>(null);

    useEffect(() => {
        setForms(initial.forms);
        setTotalSubmissions(initial.totalSubmissions);
        setServerTime(initial.serverTime);
    }, [initial.forms, initial.totalSubmissions, initial.serverTime]);

    // Auto-update jumlah pendaftar per form secara live tiap 15 detik tanpa refresh manual.
    const pollCounts = useCallback(async () => {
        if (
            typeof document !== "undefined" &&
            document.visibilityState !== "visible"
        ) {
            return;
        }
        try {
            const res = await fetch("/affiliates/live", {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
            });
            if (!res.ok) return;
            const data = (await res.json()) as {
                forms?: AffiliateFormItem[];
                summary?: { total_affiliates: number };
                serverTime?: string;
            };
            if (Array.isArray(data.forms)) {
                setForms(data.forms);
            }
            if (data.summary) {
                setTotalSubmissions(data.summary.total_affiliates);
            }
            if (data.serverTime) {
                setServerTime(data.serverTime);
            }
        } catch {
            // Abaikan error sesaat.
        }
    }, []);

    useEffect(() => {
        const timer = window.setInterval(pollCounts, 15_000);
        return () => window.clearInterval(timer);
    }, [pollCounts]);

    const activeEditorForm =
        forms.find((f) => f.id === selectedEditorFormId) ?? forms[0] ?? null;

    const copyLink = async (form: AffiliateFormItem) => {
        try {
            await navigator.clipboard.writeText(form.public_url);
            setCopiedSlug(form.slug);
            window.setTimeout(() => setCopiedSlug(null), 2200);
        } catch {
            window.prompt("Salin link formulir affiliate:", form.public_url);
        }
    };

    const lastLiveClock = serverTime
        ? new Date(serverTime).toLocaleTimeString("id-ID", {
              hour: "2-digit",
              minute: "2-digit",
              second: "2-digit",
          })
        : "—";

    return (
        <>
            <Head title="Kelola Form dan Pertanyaan Affiliate" />

            <div className="space-y-4">
                <PageHeader
                    title="Link dan Editor Pertanyaan Affiliate"
                    description={
                        canManage
                            ? "Kelola link formulir publik, ubah judul, deskripsi, pertanyaan, kode undangan, atau buat link pendaftaran baru."
                            : "Salin link formulir pendaftaran resmi JUNSO Affiliate dan tinjau daftar pertanyaan yang tampil."
                    }
                    actions={
                        <>
                            <span className="inline-flex h-11 items-center justify-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 text-[12.5px] font-medium text-success tabular-nums sm:h-9">
                                <span className="h-2 w-2 rounded-full bg-success" />
                                {totalSubmissions} pendaftar · {lastLiveClock}
                            </span>
                            {canManage && (
                                <button
                                    type="button"
                                    onClick={() => setShowCreateForm(true)}
                                    className={btn.primary}
                                >
                                    <Plus />
                                    Buat Link Form Baru
                                </button>
                            )}
                            <Link href="/affiliates" className={btn.secondary}>
                                <ArrowLeft />
                                Kembali ke Data Affiliate
                            </Link>
                        </>
                    }
                />

                {/* Daftar Kartu Link Formulir */}
                <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                    {forms.map((f) => (
                        <div
                            key={f.id}
                            className={`rounded-[10px] border bg-surface p-4 shadow-xs transition-colors ${
                                activeEditorForm?.id === f.id
                                    ? "border-navy ring-1 ring-navy/20"
                                    : "border-border-subtle"
                            }`}
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div className="min-w-0">
                                    <h3 className="text-sm font-semibold text-text-primary">
                                        {f.title}
                                    </h3>
                                    <p className="mt-0.5 text-[11px] text-text-muted">
                                        {f.submissions_count} pendaftar ·{" "}
                                        {f.fields.length} pertanyaan
                                    </p>
                                </div>
                                <div className="flex shrink-0 items-center gap-1.5">
                                    {f.require_access_code && (
                                        <span className="inline-flex items-center gap-1 rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-navy">
                                            <Lock className="h-2.5 w-2.5" />
                                            Pakai Kode
                                        </span>
                                    )}
                                    <span
                                        className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                            f.is_active
                                                ? "border-emerald-200 bg-emerald-50 text-emerald-700"
                                                : "border-rose-200 bg-rose-50 text-rose-700"
                                        }`}
                                    >
                                        {f.is_active ? "Dibuka" : "Ditutup"}
                                    </span>
                                </div>
                            </div>

                            <div className="mt-3 flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/60 px-3 py-2">
                                <code className="min-w-0 flex-1 truncate font-mono text-[11px] text-navy">
                                    {f.public_url}
                                </code>
                                <button
                                    type="button"
                                    onClick={() => copyLink(f)}
                                    className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-navy px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-navy-hover"
                                >
                                    {copiedSlug === f.slug ? (
                                        <Check className="h-3 w-3" />
                                    ) : (
                                        <Copy className="h-3 w-3" />
                                    )}
                                    {copiedSlug === f.slug
                                        ? "Tersalin"
                                        : "Salin"}
                                </button>
                            </div>

                            <div className="mt-3 flex flex-wrap items-center gap-2">
                                <a
                                    href={f.public_url}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1.5 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                >
                                    <ExternalLink className="h-3 w-3" />
                                    Buka Halaman Publik
                                </a>
                                {canManage && (
                                    <>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSelectedEditorFormId(f.id);
                                                window.setTimeout(() => {
                                                    document
                                                        .getElementById(
                                                            "form-editor-section",
                                                        )
                                                        ?.scrollIntoView({
                                                            behavior: "smooth",
                                                            block: "start",
                                                        });
                                                }, 50);
                                            }}
                                            className="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1.5 text-[11px] font-semibold text-navy hover:bg-navy hover:text-white"
                                        >
                                            <Pencil className="h-3 w-3" />
                                            Edit Formulir
                                        </button>
                                        <button
                                            type="button"
                                            disabled={busyFormId === f.id}
                                            onClick={() =>
                                                router.patch(
                                                    `/affiliates/forms/${f.id}/toggle`,
                                                    {},
                                                    {
                                                        preserveScroll: true,
                                                        onStart: () => setBusyFormId(f.id),
                                                        onFinish: () => setBusyFormId(null),
                                                    },
                                                )
                                            }
                                            className="rounded-lg border border-border-subtle px-2.5 py-1.5 text-[11px] font-semibold text-text-muted hover:text-text-primary disabled:opacity-50"
                                        >
                                            {busyFormId === f.id
                                                ? "Menyimpan..."
                                                : f.is_active
                                                  ? "Tutup Form"
                                                  : "Buka Form"}
                                        </button>
                                        {canDelete && forms.length > 1 && (
                                            <button
                                                type="button"
                                                disabled={busyFormId === f.id}
                                                onClick={() => {
                                                    if (
                                                        window.confirm(
                                                            `Hapus formulir "${f.title}"? Data pendaftar yang sudah masuk tidak hilang jika tidak ada pendaftar di formulir ini.`,
                                                        )
                                                    ) {
                                                        router.delete(
                                                            `/affiliates/forms/${f.id}`,
                                                            {
                                                                preserveScroll: true,
                                                                onStart: () => setBusyFormId(f.id),
                                                                onFinish: () => setBusyFormId(null),
                                                            },
                                                        );
                                                    }
                                                }}
                                                className="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-2 py-1.5 text-[11px] font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                                                title="Hapus formulir ini"
                                                aria-label="Hapus formulir ini"
                                            >
                                                <Trash2 className="h-3 w-3" />
                                            </button>
                                        )}
                                    </>
                                )}
                            </div>
                        </div>
                    ))}
                </div>

                {/* Editor Pertanyaan Dinamis (Owner, Admin dan Karyawan berizin) atau Pratinjau Pertanyaan */}
                {activeEditorForm && (
                    <div id="form-editor-section">
                        {canManage ? (
                            <FormBuilderEditor
                                key={`${activeEditorForm.id}-${activeEditorForm.updated_at ?? ""}`}
                                formItem={activeEditorForm}
                                onSaved={() => void pollCounts()}
                            />
                        ) : (
                            <SectionCard
                                title={`Daftar Pertanyaan: ${activeEditorForm.title}`}
                                subtitle="Pertanyaan ini tampil di halaman publik. Mengubahnya perlu izin dari Administrator."
                            >
                                <ol className="space-y-2 text-xs">
                                    {activeEditorForm.fields.map((field, i) => (
                                        <li
                                            key={field.key}
                                            className="rounded-xl border border-border-subtle bg-surface-muted/40 px-3.5 py-2.5"
                                        >
                                            <p className="font-semibold text-text-primary">
                                                {i + 1}. {field.label}{" "}
                                                {field.required && (
                                                    <span className="text-rose-600">
                                                        *
                                                    </span>
                                                )}
                                            </p>
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                Tipe:{" "}
                                                {FIELD_TYPE_LABELS[field.type]}
                                                {field.helper
                                                    ? ` · ${field.helper}`
                                                    : ""}
                                            </p>
                                        </li>
                                    ))}
                                </ol>
                            </SectionCard>
                        )}
                    </div>
                )}

                {showCreateForm && canManage && (
                    <CreateFormModal onClose={() => setShowCreateForm(false)} />
                )}
            </div>
        </>
    );
}

function FormBuilderEditor({
    formItem,
    onSaved,
}: {
    formItem: AffiliateFormItem;
    onSaved: () => void;
}) {
    const form = useForm({
        title: formItem.title,
        slug: formItem.slug,
        description: formItem.description ?? "",
        thank_you_message: formItem.thank_you_message ?? "",
        is_active: formItem.is_active,
        require_access_code: formItem.require_access_code,
        access_code: formItem.access_code ?? "",
        fields: formItem.fields.map((f) => ({
            ...f,
            placeholder: f.placeholder ?? "",
            helper: f.helper ?? "",
            options: Array.isArray(f.options) ? f.options : [],
            system_map: f.system_map ?? null,
        })),
    });

    const addField = () => {
        form.setData("fields", [
            ...form.data.fields,
            {
                key: `pertanyaan_${Date.now().toString().slice(-4)}`,
                label: "Pertanyaan Baru",
                type: "text" as FormField["type"],
                placeholder: "Tulis jawaban di sini...",
                helper: "",
                required: false,
                options: [],
                system_map: null,
            },
        ]);
    };

    const updateField = (idx: number, patch: Partial<FormField>) => {
        const next = form.data.fields.map((f, i) =>
            i === idx ? { ...f, ...patch } : f,
        );
        form.setData("fields", next);
    };

    const removeField = (idx: number) => {
        if (form.data.fields.length <= 1) return;
        form.setData(
            "fields",
            form.data.fields.filter((_, i) => i !== idx),
        );
    };

    const moveField = (idx: number, dir: -1 | 1) => {
        const target = idx + dir;
        if (target < 0 || target >= form.data.fields.length) return;
        const next = [...form.data.fields];
        const [moved] = next.splice(idx, 1);
        next.splice(target, 0, moved);
        form.setData("fields", next);
    };

    const save = (e: React.FormEvent) => {
        e.preventDefault();
        form.put(`/affiliates/forms/${formItem.id}`, {
            preserveScroll: true,
            onSuccess: () => onSaved(),
        });
    };

    const errorList = Object.values(form.errors).filter(Boolean);

    return (
        <SectionCard
            title={`Editor Formulir: ${formItem.title}`}
            subtitle="Ubah isi dan pertanyaan kapan saja. Perubahan langsung berlaku di halaman publik."
        >
            <form onSubmit={save} className="space-y-5">
                {errorList.length > 0 && (
                    <div className="rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-800">
                        <p className="font-semibold">
                            Periksa kembali isian formulir:
                        </p>
                        <ul className="mt-1 list-disc pl-4">
                            {errorList.map((msg, i) => (
                                <li key={i}>{msg}</li>
                            ))}
                        </ul>
                    </div>
                )}
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                    <div>
                        <label className="text-xs font-semibold text-text-primary">
                            Judul Formulir
                        </label>
                        <input
                            value={form.data.title}
                            onChange={(e) =>
                                form.setData("title", e.target.value)
                            }
                            required
                            className="mt-1 w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="text-xs font-semibold text-text-primary">
                            Alamat Slug Link (`/f/...`)
                        </label>
                        <input
                            value={form.data.slug}
                            onChange={(e) =>
                                form.setData(
                                    "slug",
                                    e.target.value
                                        .toLowerCase()
                                        .replace(/[^a-z0-9-]/g, ""),
                                )
                            }
                            required
                            className="mt-1 w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div>
                    <label className="text-xs font-semibold text-text-primary">
                        Deskripsi / Pengantar Formulir
                    </label>
                    <textarea
                        rows={2}
                        value={form.data.description}
                        onChange={(e) =>
                            form.setData("description", e.target.value)
                        }
                        className="mt-1 w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                <div>
                    <label className="text-xs font-semibold text-text-primary">
                        Pesan Terima Kasih Setelah Mengirim
                    </label>
                    <input
                        value={form.data.thank_you_message}
                        onChange={(e) =>
                            form.setData("thank_you_message", e.target.value)
                        }
                        className="mt-1 w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                {/* Pengaturan Keamanan Khusus Anggota Affiliate */}
                <div className="rounded-xl border border-indigo-200 bg-indigo-50/50 p-3.5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <label className="flex cursor-pointer items-center gap-2 text-xs font-semibold text-navy">
                            <input
                                type="checkbox"
                                checked={form.data.require_access_code}
                                onChange={(e) =>
                                    form.setData(
                                        "require_access_code",
                                        e.target.checked,
                                    )
                                }
                                className="h-4 w-4 rounded border-slate-300 text-navy"
                            />
                            Wajibkan Kode Undangan Khusus Anggota Affiliate
                        </label>
                        <label className="flex cursor-pointer items-center gap-2 text-xs font-semibold text-text-primary">
                            <input
                                type="checkbox"
                                checked={form.data.is_active}
                                onChange={(e) =>
                                    form.setData("is_active", e.target.checked)
                                }
                                className="h-4 w-4 rounded border-slate-300 text-navy"
                            />
                            Formulir Sedang Dibuka
                        </label>
                    </div>
                    {form.data.require_access_code && (
                        <div className="mt-2.5">
                            <label className="text-[11px] font-semibold text-navy">
                                Kode Undangan Resmi
                            </label>
                            <input
                                value={form.data.access_code}
                                onChange={(e) =>
                                    form.setData("access_code", e.target.value)
                                }
                                placeholder="Contoh: JUNSO-AFF-2026"
                                className="mt-1 w-full max-w-xs rounded-lg border border-indigo-200 bg-white px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        </div>
                    )}
                </div>

                {/* Daftar Pertanyaan Dinamis */}
                <div className="space-y-3">
                    <div className="flex items-center justify-between">
                        <h4 className="text-xs font-bold text-text-primary">
                            Daftar Pertanyaan ({form.data.fields.length})
                        </h4>
                        <button
                            type="button"
                            onClick={addField}
                            className="inline-flex items-center gap-1 rounded-xl border border-navy/25 bg-navy/5 px-3 py-1.5 text-xs font-semibold text-navy hover:bg-navy hover:text-white"
                        >
                            <Plus className="h-3.5 w-3.5" />
                            Tambah Pertanyaan
                        </button>
                    </div>

                    {form.data.fields.map((field, idx) => (
                        <div
                            key={`${field.key}-${idx}`}
                            className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3.5"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2 pb-2.5">
                                <span className="text-[11px] font-bold text-navy">
                                    Pertanyaan #{idx + 1}
                                    {field.system_map && (
                                        <span className="ml-1.5 rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-navy">
                                            Kolom utama: {field.system_map}
                                        </span>
                                    )}
                                </span>
                                <div className="flex items-center gap-1">
                                    <button
                                        type="button"
                                        onClick={() => moveField(idx, -1)}
                                        disabled={idx === 0}
                                        className="rounded border border-border-subtle bg-white p-1 text-text-muted hover:text-navy disabled:opacity-30"
                                        title="Pindah ke atas"
                                    >
                                        <ArrowUp className="h-3 w-3" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => moveField(idx, 1)}
                                        disabled={
                                            idx === form.data.fields.length - 1
                                        }
                                        className="rounded border border-border-subtle bg-white p-1 text-text-muted hover:text-navy disabled:opacity-30"
                                        title="Pindah ke bawah"
                                    >
                                        <ArrowDown className="h-3 w-3" />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => removeField(idx)}
                                        disabled={form.data.fields.length <= 1}
                                        className="rounded border border-border-subtle bg-white p-1 text-text-muted hover:text-rose-600 disabled:opacity-30"
                                        title="Hapus pertanyaan"
                                        aria-label="Hapus pertanyaan"
                                    >
                                        <Trash2 className="h-3 w-3" />
                                    </button>
                                </div>
                            </div>

                            <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-12">
                                <div className="sm:col-span-6">
                                    <label className="text-[11px] font-medium text-text-muted">
                                        Teks Pertanyaan
                                    </label>
                                    <input
                                        value={field.label}
                                        onChange={(e) =>
                                            updateField(idx, {
                                                label: e.target.value,
                                            })
                                        }
                                        required
                                        className="mt-1 w-full rounded-lg border border-border-subtle bg-white px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                                <div className="sm:col-span-4">
                                    <label className="text-[11px] font-medium text-text-muted">
                                        Tipe Jawaban
                                    </label>
                                    <select
                                        value={field.type}
                                        onChange={(e) =>
                                            updateField(idx, {
                                                type: e.target
                                                    .value as FormField["type"],
                                            })
                                        }
                                        className="mt-1 w-full rounded-lg border border-border-subtle bg-white px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    >
                                        {Object.entries(FIELD_TYPE_LABELS).map(
                                            ([val, lbl]) => (
                                                <option key={val} value={val}>
                                                    {lbl}
                                                </option>
                                            ),
                                        )}
                                    </select>
                                </div>
                                <div className="flex items-end sm:col-span-2">
                                    <label className="flex cursor-pointer items-center gap-1.5 pb-1.5 text-xs font-medium text-text-primary">
                                        <input
                                            type="checkbox"
                                            checked={Boolean(field.required)}
                                            onChange={(e) =>
                                                updateField(idx, {
                                                    required: e.target.checked,
                                                })
                                            }
                                            className="h-4 w-4 rounded border-slate-300 text-navy"
                                        />
                                        Wajib
                                    </label>
                                </div>
                            </div>

                            <div className="mt-2 grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                <div>
                                    <label className="text-[11px] font-medium text-text-muted">
                                        Contoh Isian
                                    </label>
                                    <input
                                        value={field.placeholder ?? ""}
                                        onChange={(e) =>
                                            updateField(idx, {
                                                placeholder: e.target.value,
                                            })
                                        }
                                        className="mt-1 w-full rounded-lg border border-border-subtle bg-white px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                                <div>
                                    <label className="text-[11px] font-medium text-text-muted">
                                        Keterangan / Teks Centang
                                    </label>
                                    <input
                                        value={field.helper ?? ""}
                                        onChange={(e) =>
                                            updateField(idx, {
                                                helper: e.target.value,
                                            })
                                        }
                                        className="mt-1 w-full rounded-lg border border-border-subtle bg-white px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                            </div>

                            {field.type === "image" && (
                                <p className="mt-2 rounded-lg border border-teal-200 bg-teal-50/70 px-2.5 py-1.5 text-[11px] text-teal-900">
                                    Pendaftar bisa mengunggah sampai 3 gambar.
                                    Gambarnya masuk ke SS Profil TikTok di data
                                    affiliate, dan tim bisa menambah, mengganti,
                                    atau menghapusnya lewat tombol Edit.
                                </p>
                            )}

                            {field.type === "checkbox" && (
                                <div className="mt-2">
                                    <label className="text-[11px] font-medium text-text-muted">
                                        Teks Pernyataan Kotak Centang (tampil di
                                        samping kotak centang)
                                    </label>
                                    <input
                                        value={field.options?.[0] ?? ""}
                                        onChange={(e) =>
                                            updateField(idx, {
                                                options: e.target.value
                                                    ? [e.target.value]
                                                    : [],
                                            })
                                        }
                                        placeholder="Contoh: Saya setuju data ini digunakan oleh JUNSO untuk keperluan program affiliate"
                                        className="mt-1 w-full rounded-lg border border-border-subtle bg-white px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                            )}

                            {field.type === "select" && (
                                <div className="mt-2">
                                    <label className="text-[11px] font-medium text-text-muted">
                                        Daftar Pilihan, pisahkan dengan koma
                                    </label>
                                    <input
                                        value={(field.options ?? []).join(", ")}
                                        onChange={(e) =>
                                            updateField(idx, {
                                                options: e.target.value
                                                    .split(",")
                                                    .map((s) => s.trim())
                                                    .filter(Boolean),
                                            })
                                        }
                                        placeholder="Contoh: TikTok, Shopee, Instagram"
                                        className="mt-1 w-full rounded-lg border border-border-subtle bg-white px-2.5 py-1.5 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                            )}
                        </div>
                    ))}
                </div>

                <div className="flex justify-end border-t border-border-subtle pt-4">
                    <button
                        type="submit"
                        disabled={form.processing}
                        className={btn.primary}
                    >
                        <Save />
                        {form.processing
                            ? "Menyimpan..."
                            : "Simpan Perubahan Formulir"}
                    </button>
                </div>
            </form>
        </SectionCard>
    );
}

function CreateFormModal({ onClose }: { onClose: () => void }) {
    useModalBehavior(true, onClose);
    const form = useForm({
        title: "",
        slug: "",
        description: "",
        thank_you_message:
            "Terima kasih! Data Kakak berhasil diterima tim JUNSO.",
        require_access_code: false,
        access_code: "",
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/affiliates/forms", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Buat Link Formulir Baru"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/55 p-3 sm:p-4"
        >
            <div className="max-h-[90dvh] w-full max-w-lg overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg">
                <div className="flex items-start justify-between gap-2 border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-bold text-text-primary">
                            Buat Link Formulir Baru
                        </h2>
                        <p className="text-xs text-text-muted">
                            Halaman publik otomatis terisolasi tanpa navbar dan
                            tanpa login CRM.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup form buat link"
                        className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-text-muted hover:bg-surface-muted sm:h-8 sm:w-8"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <form onSubmit={submit} className="mt-4 space-y-3 text-xs">
                    <div>
                        <label className="font-semibold text-text-primary">
                            Judul Formulir
                        </label>
                        <input
                            value={form.data.title}
                            onChange={(e) =>
                                form.setData("title", e.target.value)
                            }
                            placeholder="Contoh: Pendataan Affiliate Batch 2 Event Jakarta"
                            required
                            className="mt-1 w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="font-semibold text-text-primary">
                            Slug Link (Opsional, mis. `affiliate-batch-2`)
                        </label>
                        <input
                            value={form.data.slug}
                            onChange={(e) =>
                                form.setData(
                                    "slug",
                                    e.target.value
                                        .toLowerCase()
                                        .replace(/[^a-z0-9-]/g, ""),
                                )
                            }
                            placeholder="Otomatis dari judul bila kosong"
                            className="mt-1 w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                        {form.errors.slug && (
                            <p className="mt-1 text-[11px] text-rose-600">
                                {form.errors.slug}
                            </p>
                        )}
                    </div>
                    <div>
                        <label className="font-semibold text-text-primary">
                            Deskripsi Singkat
                        </label>
                        <textarea
                            rows={2}
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData("description", e.target.value)
                            }
                            placeholder="Tujuan pengisian data formulir ini..."
                            className="mt-1 w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>

                    <div className="rounded-xl border border-indigo-200 bg-indigo-50/50 p-3">
                        <label className="flex cursor-pointer items-center gap-2 font-semibold text-navy">
                            <input
                                type="checkbox"
                                checked={form.data.require_access_code}
                                onChange={(e) =>
                                    form.setData(
                                        "require_access_code",
                                        e.target.checked,
                                    )
                                }
                                className="h-4 w-4 rounded border-slate-300 text-navy"
                            />
                            Kunci dengan Kode Undangan Khusus Anggota
                        </label>
                        {form.data.require_access_code && (
                            <input
                                value={form.data.access_code}
                                onChange={(e) =>
                                    form.setData("access_code", e.target.value)
                                }
                                placeholder="Contoh: JUNSO-VIP-2026"
                                required
                                className="mt-2 w-full rounded-lg border border-indigo-200 bg-white px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                            />
                        )}
                    </div>

                    <div className="flex justify-end gap-2 border-t border-border-subtle pt-3">
                        <button
                            type="button"
                            onClick={onClose}
                            className={btn.secondary}
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className={btn.primary}
                        >
                            <Plus />
                            {form.processing
                                ? "Membuat..."
                                : "Buat Link Formulir"}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
