import { Link, router, useForm, usePage } from '@inertiajs/react';
import {
    Camera,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    ExternalLink,
    FileText,
    MapPin,
    MessageSquare,
    Paperclip,
    Pin,
    PinOff,
    Plus,
    Send,
    StickyNote,
    X,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { LiveCameraModal } from '@/components/live-camera-modal';
import type {
    PinnedNoteItem,
    QuickAssigneeOption,
    SharedProps,
    TaskPriorityCode,
    UserRoleCode,
} from '@/types';

const TASK_CATEGORIES = [
    { value: 'operasional', label: 'Operasional Harian' },
    { value: 'packing_order', label: 'Packing & Kirim Order' },
    { value: 'cek_stok', label: 'Cek Stok Gudang' },
    { value: 'crm_followup', label: 'Follow-up Pelanggan CRM' },
    { value: 'lainnya', label: 'Lainnya' },
] as const;

const TASK_PRIORITIES: Array<{ value: TaskPriorityCode; label: string }> = [
    { value: 'normal', label: 'Normal' },
    { value: 'high', label: 'Tinggi' },
    { value: 'urgent', label: 'Urgent' },
];

function getTodayWib(): string {
    try {
        return new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Jakarta',
        }).format(new Date());
    } catch {
        return new Date().toISOString().slice(0, 10);
    }
}

export function resolvePageContext(currentUrl: string): {
    path: string;
    label: string;
    defaultCategory: string;
} {
    const rawPath = (currentUrl || '/owner').split('#')[0] || '/owner';
    const pathname = rawPath.split('?')[0] || '/owner';

    if (pathname === '/owner/audit') {
        return {
            path: rawPath,
            label: 'Audit Keamanan',
            defaultCategory: 'operasional',
        };
    }
    if (pathname === '/owner') {
        return {
            path: rawPath,
            label: 'Laporan & Omzet',
            defaultCategory: 'operasional',
        };
    }
    if (/^\/orders\/\d+/.test(pathname)) {
        return {
            path: rawPath,
            label: 'Detail Pesanan',
            defaultCategory: 'packing_order',
        };
    }
    if (pathname.startsWith('/orders')) {
        return {
            path: rawPath,
            label: 'Pesanan & Payout',
            defaultCategory: 'packing_order',
        };
    }
    if (pathname.startsWith('/inventory')) {
        return {
            path: rawPath,
            label: 'Inventori & SKU',
            defaultCategory: 'cek_stok',
        };
    }
    if (/^\/customers\/\d+/.test(pathname)) {
        return {
            path: rawPath,
            label: 'Detail Pelanggan CRM',
            defaultCategory: 'crm_followup',
        };
    }
    if (pathname.startsWith('/customers')) {
        return {
            path: rawPath,
            label: 'Pelanggan & VIP',
            defaultCategory: 'crm_followup',
        };
    }
    if (pathname.startsWith('/tasks')) {
        return {
            path: rawPath,
            label: 'Chat & Tugas',
            defaultCategory: 'operasional',
        };
    }
    if (pathname.startsWith('/account/security')) {
        return {
            path: rawPath,
            label: 'Keamanan Akun',
            defaultCategory: 'lainnya',
        };
    }

    return {
        path: rawPath,
        label: 'Halaman Owner',
        defaultCategory: 'operasional',
    };
}

export function isStaffNavigablePath(path: string | null | undefined): boolean {
    if (!path || !path.startsWith('/') || path.startsWith('//')) {
        return false;
    }

    return !path.startsWith('/owner') && !path.startsWith('/admin');
}

export function OwnerQuickNoteModal({
    open,
    onClose,
    currentUrl,
    assignees,
}: {
    open: boolean;
    onClose: () => void;
    currentUrl: string;
    assignees: QuickAssigneeOption[];
}) {
    const context = resolvePageContext(currentUrl);

    const form = useForm({
        title: '',
        description: '',
        assigned_to: '',
        category: context.defaultCategory,
        priority: 'high' as TaskPriorityCode,
        task_date: getTodayWib(),
        due_time: '17:00',
        is_pinned_note: true,
        source_path: context.path,
        source_label: context.label,
        attachment: null as File | null,
    });
    const [cameraOpen, setCameraOpen] = useState(false);
    const [showOptions, setShowOptions] = useState(false);
    const noteFileRef = useRef<HTMLInputElement | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }
        const ctx = resolvePageContext(currentUrl);
        const today = getTodayWib();
        setShowOptions(false);
        form.setData((prev) => ({
            ...prev,
            category: ctx.defaultCategory,
            task_date: today,
            source_path: ctx.path,
            source_label: ctx.label,
        }));
    }, [open, currentUrl]);

    useEffect(() => {
        if (!open) {
            return;
        }
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                onClose();
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [open, onClose]);

    if (!open) {
        return null;
    }

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (
            !form.data.description.trim() &&
            !form.data.title.trim() &&
            !form.data.attachment
        ) {
            return;
        }
        form.transform((data) => ({
            ...data,
            assigned_to:
                data.assigned_to === '' ? null : Number(data.assigned_to),
            due_time: showOptions ? data.due_time : '',
        }));
        form.post('/tasks', {
            forceFormData: Boolean(form.data.attachment),
            preserveScroll: true,
            onSuccess: () => {
                form.reset('title', 'description', 'attachment');
                if (noteFileRef.current) noteFileRef.current.value = '';
                onClose();
            },
        });
    };

    const noteError = form.errors.title || form.errors.description;

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/50 p-0 backdrop-blur-[2px] sm:items-center sm:p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="owner-quick-note-title"
        >
            <div className="fixed inset-0" onClick={onClose} />
            <div className="relative z-10 max-h-[92dvh] w-full max-w-md overflow-y-auto rounded-t-3xl border border-border-subtle bg-surface p-5 shadow-2xl sm:rounded-2xl sm:p-6">
                <div className="flex items-start justify-between gap-3">
                    <div>
                        <h2
                            id="owner-quick-note-title"
                            className="text-base font-bold text-text-primary"
                        >
                            Kirim Note
                        </h2>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Halaman: <strong>{context.label}</strong>
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup modal catatan"
                        className="rounded-xl p-1.5 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <form onSubmit={handleSubmit} className="mt-4 space-y-3.5">
                    <div>
                        <p className="mb-1.5 text-xs font-semibold text-text-primary">
                            Untuk siapa?
                        </p>
                        <div className="flex flex-wrap gap-1.5">
                            <button
                                type="button"
                                onClick={() => form.setData('assigned_to', '')}
                                className={`rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                    form.data.assigned_to === ''
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle bg-surface-muted/60 text-text-primary hover:border-navy'
                                }`}
                            >
                                Semua Karyawan
                            </button>
                            {assignees.map((emp) => {
                                const selected =
                                    form.data.assigned_to === String(emp.id);
                                return (
                                    <button
                                        key={emp.id}
                                        type="button"
                                        onClick={() =>
                                            form.setData(
                                                'assigned_to',
                                                String(emp.id),
                                            )
                                        }
                                        className={`rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                            selected
                                                ? 'border-navy bg-navy text-white'
                                                : 'border-border-subtle bg-surface-muted/60 text-text-primary hover:border-navy'
                                        }`}
                                    >
                                        {emp.name}
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    <div>
                        <label
                            htmlFor="quick-note-text"
                            className="mb-1 block text-xs font-semibold text-text-primary"
                        >
                            Tulis Note *
                        </label>
                        <textarea
                            id="quick-note-text"
                            rows={3}
                            autoFocus
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                            placeholder="Contoh: Cek order Shopee & foto paket sebelum jam 3 sore..."
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2.5 text-xs text-text-primary outline-none focus:border-navy"
                        />
                        {noteError && (
                            <p className="mt-1 text-[11px] text-rose-600">
                                {noteError}
                            </p>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-1">
                            {TASK_PRIORITIES.map((p) => {
                                const active = form.data.priority === p.value;
                                return (
                                    <button
                                        key={p.value}
                                        type="button"
                                        onClick={() =>
                                            form.setData('priority', p.value)
                                        }
                                        className={`rounded-lg border px-2.5 py-1 text-[11px] font-semibold transition-colors ${
                                            active
                                                ? p.value === 'urgent'
                                                    ? 'border-rose-600 bg-rose-600 text-white'
                                                    : p.value === 'high'
                                                      ? 'border-amber-500 bg-amber-500 text-white'
                                                      : 'border-navy bg-navy text-white'
                                                : 'border-border-subtle bg-surface-muted/50 text-text-muted hover:text-text-primary'
                                        }`}
                                    >
                                        {p.label}
                                    </button>
                                );
                            })}
                        </div>

                        <label className="flex cursor-pointer items-center gap-1.5 rounded-lg border border-teal-200 bg-teal-50/70 px-2.5 py-1 text-[11px] font-semibold text-teal-900">
                            <input
                                type="checkbox"
                                checked={form.data.is_pinned_note}
                                onChange={(e) =>
                                    form.setData(
                                        'is_pinned_note',
                                        e.target.checked,
                                    )
                                }
                                className="h-3.5 w-3.5 accent-teal-700"
                            />
                            Tempel di layar staf
                        </label>
                    </div>

                    <div>
                        <input
                            ref={noteFileRef}
                            type="file"
                            accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,image/jpeg,image/png,image/webp"
                            onChange={(e) =>
                                form.setData(
                                    'attachment',
                                    e.target.files?.[0] ?? null,
                                )
                            }
                            className="hidden"
                        />
                        <div className="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                onClick={() => setCameraOpen(true)}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-teal-200 bg-teal-50 px-3 py-1.5 text-xs font-bold text-teal-800 hover:bg-teal-100"
                            >
                                <Camera className="h-3.5 w-3.5" />
                                Kamera Live
                            </button>
                            <button
                                type="button"
                                onClick={() => noteFileRef.current?.click()}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-border-subtle bg-surface-muted/60 px-3 py-1.5 text-xs font-semibold text-text-primary hover:border-navy hover:text-navy"
                            >
                                <Paperclip className="h-3.5 w-3.5" />
                                Pilih File
                            </button>
                            {form.data.attachment && (
                                <span className="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-navy">
                                    <span className="max-w-[160px] truncate">
                                        {form.data.attachment.name}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            form.setData('attachment', null);
                                            if (noteFileRef.current) {
                                                noteFileRef.current.value = '';
                                            }
                                        }}
                                        className="text-rose-600 hover:text-rose-800"
                                    >
                                        <X className="h-3 w-3" />
                                    </button>
                                </span>
                            )}
                        </div>
                        {form.errors.attachment && (
                            <p className="mt-1 text-[11px] text-rose-600">
                                {form.errors.attachment}
                            </p>
                        )}
                    </div>

                    <div>
                        <button
                            type="button"
                            onClick={() => setShowOptions((prev) => !prev)}
                            className="inline-flex items-center gap-1 text-[11px] font-semibold text-text-muted hover:text-navy"
                        >
                            {showOptions ? (
                                <ChevronUp className="h-3.5 w-3.5" />
                            ) : (
                                <ChevronDown className="h-3.5 w-3.5" />
                            )}
                            {showOptions
                                ? 'Sembunyikan jam & kategori'
                                : 'Atur tanggal, jam, atau kategori (opsional)'}
                        </button>

                        {showOptions && (
                            <div className="mt-2.5 space-y-2.5 rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                        Judul Singkat (Opsional)
                                    </label>
                                    <input
                                        type="text"
                                        value={form.data.title}
                                        onChange={(e) =>
                                            form.setData(
                                                'title',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Otomatis dari baris pertama note"
                                        className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs outline-none focus:border-navy"
                                    />
                                </div>
                                <div className="grid gap-2 sm:grid-cols-3">
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Kategori
                                        </label>
                                        <select
                                            value={form.data.category}
                                            onChange={(e) =>
                                                form.setData(
                                                    'category',
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
                                        >
                                            {TASK_CATEGORIES.map((c) => (
                                                <option
                                                    key={c.value}
                                                    value={c.value}
                                                >
                                                    {c.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Tanggal
                                        </label>
                                        <input
                                            type="date"
                                            value={form.data.task_date}
                                            onChange={(e) =>
                                                form.setData(
                                                    'task_date',
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
                                        />
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                            Batas Jam (WIB)
                                        </label>
                                        <input
                                            type="time"
                                            value={form.data.due_time}
                                            onChange={(e) =>
                                                form.setData(
                                                    'due_time',
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
                                        />
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                        <Link
                            href="/tasks"
                            onClick={onClose}
                            className="text-xs font-semibold text-navy hover:underline"
                        >
                            Buka Chat →
                        </Link>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                onClick={onClose}
                                className="rounded-xl border border-border-subtle px-3.5 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    (!form.data.description.trim() &&
                                        !form.data.title.trim() &&
                                        !form.data.attachment)
                                }
                                className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <Send className="h-3.5 w-3.5" />
                                Kirim Note
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title="Kamera Lampiran Note"
                onCapture={(file) => form.setData('attachment', file)}
            />
        </div>
    );
}

export function PinnedNotesBanner({
    role,
    pinnedNotes,
    currentUrl,
    onOpenQuickNote,
}: {
    role: UserRoleCode;
    pinnedNotes: PinnedNoteItem[];
    currentUrl: string;
    onOpenQuickNote?: () => void;
}) {
    const [ownerExpanded, setOwnerExpanded] = useState(false);
    const [staffMinimized, setStaffMinimized] = useState(false);
    const [replyTaskId, setReplyTaskId] = useState<number | null>(null);
    const [replyText, setReplyText] = useState('');
    const [replyFile, setReplyFile] = useState<File | null>(null);
    const [cameraOpen, setCameraOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const replyFileRef = useRef<HTMLInputElement | null>(null);
    const { errors } = usePage<SharedProps & { errors?: Record<string, string> }>().props;
    const attachmentError = errors?.attachment;

    if (pinnedNotes.length === 0) {
        return null;
    }

    const priorityClass = (p: TaskPriorityCode) => {
        if (p === 'urgent') {
            return 'border-rose-200 bg-rose-50 text-rose-700';
        }
        if (p === 'high') {
            return 'border-amber-200 bg-amber-50 text-amber-800';
        }
        return 'border-teal-200 bg-teal-50 text-teal-800';
    };

    if (role === 'owner') {
        return (
            <div className="mb-5 rounded-2xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2 text-xs font-bold text-indigo-950">
                        <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-navy text-white">
                            <Pin className="h-3.5 w-3.5" />
                        </span>
                        <span>
                            {pinnedNotes.length} Note aktif untuk Karyawan
                        </span>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        {onOpenQuickNote && (
                            <button
                                type="button"
                                onClick={onOpenQuickNote}
                                className="inline-flex items-center gap-1 rounded-lg bg-navy px-2.5 py-1.5 text-[11px] font-bold text-white hover:bg-navy-hover"
                            >
                                <Plus className="h-3 w-3" />
                                Tambah
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() => setOwnerExpanded((prev) => !prev)}
                            className="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-white px-2.5 py-1.5 text-[11px] font-bold text-navy hover:bg-indigo-50"
                        >
                            {ownerExpanded ? (
                                <>
                                    Tutup
                                    <ChevronUp className="h-3 w-3" />
                                </>
                            ) : (
                                <>
                                    Kelola
                                    <ChevronDown className="h-3 w-3" />
                                </>
                            )}
                        </button>
                    </div>
                </div>

                {ownerExpanded && (
                    <div className="mt-3 grid gap-2.5 sm:grid-cols-2">
                        {pinnedNotes.map((note) => (
                            <div
                                key={note.id}
                                className="flex flex-col justify-between gap-2 rounded-xl border border-indigo-200/70 bg-white p-3 text-xs shadow-xs"
                            >
                                <div>
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span
                                            className={`rounded border px-1.5 py-0.5 text-[9px] font-bold uppercase ${priorityClass(note.priority)}`}
                                        >
                                            {note.priority_label}
                                        </span>
                                        <span className="rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[9px] font-semibold text-text-muted">
                                            {note.status_label}
                                        </span>
                                        <span className="text-[10px] font-semibold text-navy">
                                            Untuk: {note.assignee_name}
                                        </span>
                                    </div>
                                    <p className="mt-1 font-bold text-text-primary">
                                        {note.title}
                                    </p>
                                    {note.source_label && (
                                        <p className="mt-0.5 text-[10px] text-text-muted">
                                            Dari halaman: {note.source_label}
                                        </p>
                                    )}
                                    {note.latest_attachment_url && (
                                        <a
                                            href={note.latest_attachment_url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="mt-1.5 inline-flex max-w-full items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-navy hover:bg-indigo-100"
                                        >
                                            <FileText className="h-3 w-3 shrink-0" />
                                            <span className="truncate">
                                                {note.latest_attachment_name ||
                                                    'Lampiran Note'}
                                            </span>
                                        </a>
                                    )}
                                </div>

                                <div className="flex items-center justify-between gap-2 border-t border-border-subtle pt-2">
                                    <Link
                                        href={`/tasks?task=${note.id}`}
                                        className="text-[11px] font-bold text-navy hover:underline"
                                    >
                                        Buka Chat ({note.messages_count})
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            router.patch(
                                                `/tasks/${note.id}/pin`,
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                        className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2 py-1 text-[10px] font-semibold text-text-muted hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700"
                                    >
                                        <PinOff className="h-3 w-3" />
                                        Lepas Pin
                                    </button>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        );
    }

    if (role !== 'karyawan') {
        return null;
    }

    const cleanCurrentPath = currentUrl.split('#')[0];

    const sendNoteMessage = (
        noteId: number,
        markSubmitted = false,
    ) => {
        const msg = replyText.trim();
        if (!msg && !replyFile && !markSubmitted) {
            return;
        }
        setSubmitting(true);
        if (markSubmitted) {
            if (replyFile) {
                router.post(
                    `/tasks/${noteId}/status`,
                    {
                        _method: 'patch',
                        status: 'submitted',
                        note: msg || null,
                        attachment: replyFile,
                    },
                    {
                        forceFormData: true,
                        preserveScroll: true,
                        onSuccess: () => {
                            setReplyText('');
                            setReplyFile(null);
                            setReplyTaskId(null);
                        },
                        onFinish: () => setSubmitting(false),
                    },
                );
                return;
            }
            router.patch(
                `/tasks/${noteId}/status`,
                { status: 'submitted', note: msg || null },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setReplyText('');
                        setReplyFile(null);
                        setReplyTaskId(null);
                    },
                    onFinish: () => setSubmitting(false),
                },
            );
            return;
        }

        router.post(
            `/tasks/${noteId}/messages`,
            {
                message: msg,
                attachment: replyFile,
                is_proof: Boolean(replyFile),
            },
            {
                forceFormData: Boolean(replyFile),
                preserveScroll: true,
                onSuccess: () => {
                    setReplyText('');
                    setReplyFile(null);
                    setReplyTaskId(null);
                },
                onFinish: () => setSubmitting(false),
            },
        );
    };

    if (staffMinimized) {
        return (
            <div className="mb-5 flex items-center justify-between rounded-2xl border border-teal-200 bg-teal-50/90 px-4 py-2.5 text-xs">
                <span className="flex items-center gap-2 font-bold text-teal-900">
                    <StickyNote className="h-4 w-4 text-teal-700" />
                    Ada {pinnedNotes.length} Note &amp; Tugas Penting dari Owner
                </span>
                <button
                    type="button"
                    onClick={() => setStaffMinimized(false)}
                    className="rounded-lg bg-teal-700 px-3 py-1 text-[11px] font-bold text-white hover:bg-teal-800"
                >
                    Tampilkan Note
                </button>
            </div>
        );
    }

    return (
        <section
            aria-label="Note dan Instruksi Owner"
            className="mb-5 rounded-2xl border border-teal-200 bg-gradient-to-br from-teal-50/90 via-white to-emerald-50/60 p-4 shadow-xs"
        >
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <span className="flex h-7 w-7 items-center justify-center rounded-xl bg-teal-700 text-white">
                        <StickyNote className="h-3.5 w-3.5" />
                    </span>
                    <div>
                        <h2 className="text-xs font-bold text-teal-950 sm:text-sm">
                            Note dari Owner ({pinnedNotes.length})
                        </h2>
                    </div>
                </div>

                <div className="flex items-center gap-2">
                    <Link
                        href="/tasks"
                        className="text-[11px] font-bold text-teal-800 hover:underline"
                    >
                        Semua Tugas →
                    </Link>
                    <button
                        type="button"
                        onClick={() => setStaffMinimized(true)}
                        className="rounded-lg border border-teal-200 bg-white px-2.5 py-1 text-[11px] font-semibold text-teal-800 hover:bg-teal-50"
                    >
                        Lipat
                    </button>
                </div>
            </div>

            <div className="space-y-2.5">
                {pinnedNotes.map((note) => {
                    const showSourceLink =
                        isStaffNavigablePath(note.source_path) &&
                        note.source_path !== cleanCurrentPath;
                    const isReplying = replyTaskId === note.id;

                    return (
                        <div
                            key={note.id}
                            className="rounded-xl border border-teal-200/80 bg-white p-3.5 shadow-2xs"
                        >
                            <div className="flex flex-col gap-2.5 sm:flex-row sm:items-start sm:justify-between">
                                <div className="min-w-0 space-y-1">
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        <span
                                            className={`rounded border px-2 py-0.5 text-[10px] font-bold uppercase ${priorityClass(note.priority)}`}
                                        >
                                            {note.priority_label}
                                        </span>
                                        <span className="rounded border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-bold text-text-primary uppercase">
                                            {note.status_label}
                                        </span>
                                        <span className="text-[10px] font-semibold text-text-muted">
                                            Dari {note.creator_name} ·{' '}
                                            {note.assignee_name}
                                            {note.due_time
                                                ? ` · Batas ${note.due_time} WIB`
                                                : ''}
                                        </span>
                                    </div>

                                    <p className="text-xs font-extrabold text-text-primary sm:text-sm">
                                        {note.title}
                                    </p>

                                    {note.description && (
                                        <p className="text-xs leading-relaxed text-text-muted">
                                            {note.description}
                                        </p>
                                    )}

                                    {note.source_label && (
                                        <div className="pt-0.5">
                                            {showSourceLink &&
                                            note.source_path ? (
                                                <Link
                                                    href={note.source_path}
                                                    className="inline-flex items-center gap-1 rounded-lg border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-bold text-teal-800 hover:bg-teal-100"
                                                >
                                                    <MapPin className="h-3 w-3" />
                                                    Terkait:{' '}
                                                    {note.source_label}
                                                    <ExternalLink className="h-2.5 w-2.5" />
                                                </Link>
                                            ) : (
                                                <span className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-semibold text-text-muted">
                                                    <MapPin className="h-3 w-3" />
                                                    Dari: {note.source_label}
                                                </span>
                                            )}
                                        </div>
                                    )}

                                    {note.latest_attachment_url && (
                                        <div className="pt-0.5">
                                            <a
                                                href={
                                                    note.latest_attachment_url
                                                }
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex max-w-full items-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-navy hover:bg-indigo-100"
                                            >
                                                <FileText className="h-3.5 w-3.5 shrink-0" />
                                                <span className="truncate">
                                                    Lampiran:{' '}
                                                    {note.latest_attachment_name ||
                                                        'Unduh File'}
                                                </span>
                                            </a>
                                        </div>
                                    )}
                                </div>

                                <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                    {(note.status === 'pending' ||
                                        note.status === 'revision') && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                router.patch(
                                                    `/tasks/${note.id}/status`,
                                                    { status: 'in_progress' },
                                                    { preserveScroll: true },
                                                )
                                            }
                                            className="rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1.5 text-[11px] font-bold text-sky-700 hover:bg-sky-100"
                                        >
                                            Kerjakan
                                        </button>
                                    )}

                                            <Link
                                                href={`/tasks?task=${note.id}`}
                                                className="inline-flex items-center gap-1 rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1.5 text-[11px] font-bold text-teal-800 hover:bg-teal-100"
                                            >
                                                Chat
                                                {typeof note.proof_count ===
                                                    'number' &&
                                                    note.proof_count > 0 && (
                                                        <span className="tabular-nums rounded bg-teal-700 px-1 text-[9px] text-white">
                                                            {note.proof_count}{' '}
                                                            bukti
                                                        </span>
                                                    )}
                                            </Link>

                                    <button
                                        type="button"
                                        onClick={() => {
                                            setReplyTaskId(
                                                isReplying ? null : note.id,
                                            );
                                            setReplyText('');
                                            setReplyFile(null);
                                        }}
                                        className="inline-flex items-center gap-1 rounded-lg bg-teal-700 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-teal-800"
                                    >
                                        <MessageSquare className="h-3 w-3" />
                                        {isReplying ? 'Tutup' : 'Balas'}
                                    </button>
                                </div>
                            </div>

                            {isReplying && (
                                <div className="mt-3 space-y-2 border-t border-border-subtle pt-3">
                                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                                        <input
                                            ref={replyFileRef}
                                            type="file"
                                            accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,image/jpeg,image/png,image/webp"
                                            onChange={(e) =>
                                                setReplyFile(
                                                    e.target.files?.[0] ?? null,
                                                )
                                            }
                                            className="hidden"
                                        />
                                        <div className="flex flex-wrap items-center gap-1.5 sm:shrink-0">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setCameraOpen(true)
                                                }
                                                className="inline-flex shrink-0 items-center justify-center gap-1 rounded-xl border border-teal-200 bg-teal-50 px-3 py-1.5 text-[11px] font-bold text-teal-800 hover:bg-teal-100"
                                            >
                                                <Camera className="h-3.5 w-3.5" />
                                                Kamera
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    replyFileRef.current?.click()
                                                }
                                                className="inline-flex shrink-0 items-center justify-center gap-1 rounded-xl border border-border-subtle bg-surface-muted/60 px-3 py-1.5 text-[11px] font-semibold text-text-primary hover:border-teal-700 hover:text-teal-800"
                                            >
                                                <Paperclip className="h-3.5 w-3.5" />
                                                <span className="max-w-[140px] truncate">
                                                    {replyFile
                                                        ? replyFile.name
                                                        : 'File / Foto'}
                                                </span>
                                            </button>
                                        </div>
                                        <input
                                            type="text"
                                            value={replyText}
                                            onChange={(e) =>
                                                setReplyText(e.target.value)
                                            }
                                            placeholder="Tulis pesan untuk Owner..."
                                            className="min-w-0 flex-1 rounded-xl border border-border-subtle px-3 py-1.5 text-xs outline-none focus:border-teal-700"
                                        />
                                        <div className="flex flex-wrap gap-1.5">
                                            <button
                                                type="button"
                                                disabled={
                                                    submitting ||
                                                    (!replyText.trim() &&
                                                        !replyFile)
                                                }
                                                onClick={() =>
                                                    sendNoteMessage(
                                                        note.id,
                                                        false,
                                                    )
                                                }
                                                className="inline-flex items-center gap-1 rounded-xl border border-teal-200 bg-teal-50 px-3 py-1.5 text-[11px] font-bold text-teal-800 hover:bg-teal-100 disabled:opacity-50"
                                            >
                                                <Send className="h-3 w-3" />
                                                Kirim
                                            </button>
                                            {note.status !== 'submitted' && (
                                                <button
                                                    type="button"
                                                    disabled={submitting}
                                                    onClick={() =>
                                                        sendNoteMessage(
                                                            note.id,
                                                            true,
                                                        )
                                                    }
                                                    className="inline-flex items-center gap-1 rounded-xl bg-teal-700 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-teal-800 disabled:opacity-50"
                                                >
                                                    <CheckCircle2 className="h-3 w-3" />
                                                    Selesai
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                    {attachmentError && (
                                        <p className="text-[11px] font-medium text-rose-600">
                                            {attachmentError}
                                        </p>
                                    )}
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title="Kamera Bukti Note"
                onCapture={(file) => setReplyFile(file)}
            />
        </section>
    );
}
