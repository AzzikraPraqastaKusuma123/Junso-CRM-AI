import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    CheckCircle2,
    Clock,
    MapPin,
    MessageSquare,
    Pin,
    PinOff,
    Plus,
    RotateCcw,
    Send,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { isStaffNavigablePath } from '@/components/owner-note-widgets';
import { SectionCard } from '@/components/ui';
import { formatDateTime } from '@/lib/format';
import type {
    SharedProps,
    TaskPriorityCode,
    TaskStatusCode,
} from '@/types';

type TaskMessageRow = {
    id: number;
    user_id: number;
    sender_name: string;
    sender_role: string;
    sender_role_label: string;
    is_mine: boolean;
    message: string;
    message_type: string;
    created_at: string | null;
};

type TaskRow = {
    id: number;
    title: string;
    description: string | null;
    category: string;
    category_label: string;
    priority: TaskPriorityCode;
    priority_label: string;
    status: TaskStatusCode;
    status_label: string;
    task_date: string;
    due_time: string | null;
    is_pinned_note: boolean;
    source_path: string | null;
    source_label: string | null;
    creator_name: string;
    creator_role_label: string;
    assigned_to: number | null;
    assignee_name: string;
    submitted_at: string | null;
    completed_at: string | null;
    created_at: string | null;
    messages: TaskMessageRow[];
};

type TasksPageProps = SharedProps & {
    tasks: TaskRow[];
    canAssign: boolean;
    employees: Array<{ id: number; name: string; role_label: string }>;
    todayDate: string;
    filters: { date: string; status: string; assignee: string };
    stats: {
        total_all: number;
        today_total: number;
        pending: number;
        in_progress: number;
        submitted: number;
        completed: number;
        revision: number;
    };
    statuses: Array<{ value: TaskStatusCode; label: string }>;
    priorities: Array<{ value: TaskPriorityCode; label: string }>;
    categories: Array<{ value: string; label: string }>;
};

export default function TasksIndex() {
    const {
        auth,
        tasks,
        canAssign,
        employees,
        todayDate,
        filters,
        stats,
        statuses,
        priorities,
        categories,
    } = usePage<TasksPageProps>().props;

    const [showForm, setShowForm] = useState(false);

    const createForm = useForm({
        title: '',
        description: '',
        assigned_to: '' as string,
        category: 'operasional',
        priority: 'normal' as TaskPriorityCode,
        task_date: todayDate,
        due_time: '16:00',
        is_pinned_note: false,
        source_path: '/tasks',
        source_label: 'Tugas Harian & Feedback',
    });

    const navigate = (patch: Partial<TasksPageProps['filters']>) => {
        router.get(
            '/tasks',
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    const submitTask = (e: React.FormEvent) => {
        e.preventDefault();
        createForm.transform((data) => ({
            ...data,
            assigned_to: data.assigned_to === '' ? null : Number(data.assigned_to),
        }));
        createForm.post('/tasks', {
            onSuccess: () => {
                createForm.reset('title', 'description');
                setShowForm(false);
            },
        });
    };

    return (
        <>
            <Head title="Tugas Harian & Feedback" />

            <div className="space-y-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="text-xl font-bold tracking-tight text-text-primary sm:text-2xl">
                            Catatan &amp; Tugas Harian Tim
                        </h1>
                        <p className="mt-0.5 text-xs text-text-muted sm:text-sm">
                            {canAssign
                                ? 'Buat instruksi kerja harian untuk staf, pantau progresnya, dan balas kendala lapangan di satu tempat.'
                                : 'Daftar pekerjaan Anda dari Owner. Klik Mulai Kerjakan, kirim pesan kendala, atau Laporkan Selesai.'}
                        </p>
                    </div>

                    <div className="flex items-center gap-2">
                        <Link
                            href={auth.user?.home_path ?? '/owner'}
                            className="rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                        >
                            ← Dashboard
                        </Link>
                        {canAssign && (
                            <button
                                type="button"
                                onClick={() => setShowForm((prev) => !prev)}
                                className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white shadow-[0_6px_16px_rgba(91,76,228,0.25)] hover:bg-navy-hover"
                            >
                                <Plus className="h-4 w-4" />
                                Buat Tugas Harian
                            </button>
                        )}
                    </div>
                </div>

                {/* Ringkasan Pelaporan Tugas */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs">
                        <p className="text-xs font-medium text-text-muted">
                            Tugas Hari Ini ({todayDate})
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-extrabold text-text-primary">
                            {stats.today_total}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Total arsip {stats.total_all} tugas
                        </p>
                    </div>
                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs">
                        <p className="text-xs font-medium text-text-muted">
                            Belum Selesai
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-extrabold text-amber-600">
                            {stats.pending + stats.in_progress + stats.revision}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {stats.in_progress} dikerjakan · {stats.revision}{' '}
                            revisi
                        </p>
                    </div>
                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs">
                        <p className="text-xs font-medium text-text-muted">
                            Dilaporkan Karyawan
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-extrabold text-navy">
                            {stats.submitted}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Menunggu review Owner
                        </p>
                    </div>
                    <div className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs">
                        <p className="text-xs font-medium text-text-muted">
                            Disetujui Selesai
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-extrabold text-emerald-600">
                            {stats.completed}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Tugas tuntas terverifikasi
                        </p>
                    </div>
                </div>

                {/* Form Buat Tugas (Hanya Owner & Administrator) */}
                {canAssign && showForm && (
                    <SectionCard
                        title="Buat Tugas Harian Baru untuk Karyawan"
                        subtitle="Tugas langsung muncul di akun karyawan terpilih beserta kolom feedback & balasan pesan"
                    >
                        <form onSubmit={submitTask} className="space-y-4">
                            <div className="grid gap-3 md:grid-cols-2">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Judul Tugas Harian
                                    </label>
                                    <input
                                        type="text"
                                        required
                                        value={createForm.data.title}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'title',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Contoh: Packing semua order Shopee & cek stok JUNSOFW"
                                        className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                                    />
                                    {createForm.errors.title && (
                                        <p className="mt-1 text-[11px] text-danger">
                                            {createForm.errors.title}
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Ditugaskan Kepada
                                    </label>
                                    <select
                                        value={createForm.data.assigned_to}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'assigned_to',
                                                e.target.value,
                                            )
                                        }
                                        className="w-full rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs font-semibold outline-none focus:border-navy"
                                    >
                                        <option value="">
                                            Semua Karyawan (Tim Operasional)
                                        </option>
                                        {employees.map((emp) => (
                                            <option
                                                key={emp.id}
                                                value={String(emp.id)}
                                            >
                                                {emp.name} ({emp.role_label})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>

                            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Kategori
                                    </label>
                                    <select
                                        value={createForm.data.category}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'category',
                                                e.target.value,
                                            )
                                        }
                                        className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                                    >
                                        {categories.map((cat) => (
                                            <option
                                                key={cat.value}
                                                value={cat.value}
                                            >
                                                {cat.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Prioritas
                                    </label>
                                    <select
                                        value={createForm.data.priority}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'priority',
                                                e.target
                                                    .value as TaskPriorityCode,
                                            )
                                        }
                                        className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                                    >
                                        {priorities.map((p) => (
                                            <option
                                                key={p.value}
                                                value={p.value}
                                            >
                                                {p.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Tanggal Tugas
                                    </label>
                                    <input
                                        type="date"
                                        required
                                        value={createForm.data.task_date}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'task_date',
                                                e.target.value,
                                            )
                                        }
                                        className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                                    />
                                </div>

                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Batas Jam (WIB)
                                    </label>
                                    <input
                                        type="time"
                                        value={createForm.data.due_time}
                                        onChange={(e) =>
                                            createForm.setData(
                                                'due_time',
                                                e.target.value,
                                            )
                                        }
                                        className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                                    />
                                </div>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Instruksi / Detail Tugas
                                </label>
                                <textarea
                                    rows={3}
                                    value={createForm.data.description}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'description',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Tuliskan langkah atau catatan detail yang perlu dikerjakan dan dilaporkan karyawan..."
                                    className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                                />
                            </div>

                            <label className="flex cursor-pointer items-center gap-2.5 rounded-xl border border-teal-200/80 bg-teal-50/70 px-3.5 py-2.5 text-xs">
                                <input
                                    type="checkbox"
                                    checked={createForm.data.is_pinned_note}
                                    onChange={(e) =>
                                        createForm.setData(
                                            'is_pinned_note',
                                            e.target.checked,
                                        )
                                    }
                                    className="h-4 w-4 rounded border-teal-400 text-teal-700 accent-teal-700"
                                />
                                <span className="font-semibold text-teal-950">
                                    Tempelkan juga sebagai Note Halaman di atas
                                    workspace Karyawan
                                </span>
                            </label>

                            <div className="flex justify-end gap-2">
                                <button
                                    type="button"
                                    onClick={() => setShowForm(false)}
                                    className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={createForm.processing}
                                    className="rounded-xl bg-navy px-5 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    Kirim Tugas ke Karyawan
                                </button>
                            </div>
                        </form>
                    </SectionCard>
                )}

                {/* Filter Bar */}
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border-subtle bg-surface p-3.5">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <button
                            type="button"
                            onClick={() => navigate({ date: 'all' })}
                            className={`rounded-xl px-3 py-1.5 text-xs font-semibold ${
                                filters.date === 'all'
                                    ? 'bg-navy text-white'
                                    : 'bg-surface-muted text-text-muted hover:text-text-primary'
                            }`}
                        >
                            Semua Tanggal
                        </button>
                        <button
                            type="button"
                            onClick={() => navigate({ date: 'today' })}
                            className={`rounded-xl px-3 py-1.5 text-xs font-semibold ${
                                filters.date === 'today'
                                    ? 'bg-navy text-white'
                                    : 'bg-surface-muted text-text-muted hover:text-text-primary'
                            }`}
                        >
                            Hari Ini
                        </button>
                        <input
                            type="date"
                            value={
                                filters.date !== 'all' &&
                                filters.date !== 'today'
                                    ? filters.date
                                    : ''
                            }
                            onChange={(e) =>
                                navigate({
                                    date: e.target.value || 'all',
                                })
                            }
                            className="rounded-xl border border-border-subtle px-2.5 py-1 text-xs outline-none focus:border-navy"
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <select
                            value={filters.status}
                            onChange={(e) =>
                                navigate({ status: e.target.value })
                            }
                            className="rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold outline-none focus:border-navy"
                        >
                            <option value="all">Semua Status</option>
                            {statuses.map((s) => (
                                <option key={s.value} value={s.value}>
                                    {s.label}
                                </option>
                            ))}
                        </select>

                        {canAssign && (
                            <select
                                value={filters.assignee}
                                onChange={(e) =>
                                    navigate({ assignee: e.target.value })
                                }
                                className="rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold outline-none focus:border-navy"
                            >
                                <option value="all">Semua Penerima</option>
                                <option value="team">Semua Karyawan</option>
                                {employees.map((emp) => (
                                    <option
                                        key={emp.id}
                                        value={String(emp.id)}
                                    >
                                        {emp.name}
                                    </option>
                                ))}
                            </select>
                        )}
                    </div>
                </div>

                {/* Daftar Kartu Tugas + Feedback & Balasan */}
                {tasks.length === 0 ? (
                    <div className="rounded-2xl border border-dashed border-border-subtle bg-surface p-10 text-center text-xs text-text-muted">
                        Belum ada tugas harian pada filter ini.
                    </div>
                ) : (
                    <div className="space-y-4">
                        {tasks.map((task) => (
                            <TaskCard
                                key={task.id}
                                task={task}
                                canAssign={canAssign}
                            />
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

function TaskCard({
    task,
    canAssign,
}: {
    task: TaskRow;
    canAssign: boolean;
}) {
    const [reply, setReply] = useState('');
    const [sending, setSending] = useState(false);

    const priorityStyle = (p: TaskPriorityCode) => {
        if (p === 'urgent') return 'border-rose-200 bg-rose-50 text-rose-700';
        if (p === 'high') return 'border-amber-200 bg-amber-50 text-amber-800';
        return 'border-slate-200 bg-slate-100 text-slate-700';
    };

    const statusStyle = (s: TaskStatusCode) => {
        switch (s) {
            case 'completed':
                return 'border-emerald-200 bg-emerald-50 text-emerald-700';
            case 'submitted':
                return 'border-navy/25 bg-navy/10 text-navy';
            case 'in_progress':
                return 'border-sky-200 bg-sky-50 text-sky-700';
            case 'revision':
                return 'border-rose-200 bg-rose-50 text-rose-700';
            default:
                return 'border-amber-200 bg-amber-50 text-amber-800';
        }
    };

    const changeStatus = (nextStatus: TaskStatusCode, withNote = false) => {
        const note = withNote ? reply.trim() : '';
        router.patch(
            `/tasks/${task.id}/status`,
            { status: nextStatus, note: note || null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (withNote) setReply('');
                },
            },
        );
    };

    const sendFeedback = (e: React.FormEvent) => {
        e.preventDefault();
        if (!reply.trim()) return;
        setSending(true);
        router.post(
            `/tasks/${task.id}/messages`,
            { message: reply.trim() },
            {
                preserveScroll: true,
                onSuccess: () => setReply(''),
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <section className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-[0_6px_24px_rgba(23,26,47,0.04)] sm:p-5">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0 space-y-1.5">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span
                            className={`rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${statusStyle(task.status)}`}
                        >
                            {task.status_label}
                        </span>
                        <span
                            className={`rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${priorityStyle(task.priority)}`}
                        >
                            {task.priority_label}
                        </span>
                        <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-semibold text-text-muted">
                            {task.category_label}
                        </span>
                        {task.is_pinned_note && (
                            <span className="inline-flex items-center gap-1 rounded-md border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-navy uppercase">
                                <Pin className="h-2.5 w-2.5" />
                                Note Halaman
                            </span>
                        )}
                        {task.source_label &&
                            (canAssign || isStaffNavigablePath(task.source_path)) &&
                            task.source_path ? (
                            <Link
                                href={task.source_path}
                                className="inline-flex items-center gap-1 rounded-md border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-bold text-teal-800 hover:bg-teal-100"
                            >
                                <MapPin className="h-2.5 w-2.5" />
                                {task.source_label}
                            </Link>
                        ) : task.source_label ? (
                            <span className="inline-flex items-center gap-1 rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-semibold text-text-muted">
                                <MapPin className="h-2.5 w-2.5" />
                                {task.source_label}
                            </span>
                        ) : null}
                        <span className="inline-flex items-center gap-1 text-[11px] font-medium text-text-muted">
                            <Clock className="h-3 w-3" />
                            {task.task_date}
                            {task.due_time ? ` · Batas ${task.due_time} WIB` : ''}
                        </span>
                    </div>

                    <h2 className="text-base font-extrabold text-text-primary">
                        {task.title}
                    </h2>
                    {task.description && (
                        <p className="text-xs leading-relaxed text-text-muted">
                            {task.description}
                        </p>
                    )}
                    <p className="text-[11px] text-text-muted">
                        Dari: <strong className="text-text-primary">{task.creator_name}</strong> ·
                        Untuk: <strong className="text-navy">{task.assignee_name}</strong>
                    </p>
                </div>

                {/* Tombol Aksi Status per Role */}
                <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                    {!canAssign ? (
                        <>
                            {task.status !== 'in_progress' &&
                                task.status !== 'completed' && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            changeStatus('in_progress')
                                        }
                                        className="rounded-xl border border-sky-200 bg-sky-50 px-3 py-1.5 text-xs font-bold text-sky-700 hover:bg-sky-100"
                                    >
                                        Mulai Kerjakan
                                    </button>
                                )}
                            {task.status !== 'submitted' &&
                                task.status !== 'completed' && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            changeStatus('submitted', true)
                                        }
                                        className="inline-flex items-center gap-1 rounded-xl bg-navy px-3.5 py-1.5 text-xs font-bold text-white hover:bg-navy-hover"
                                    >
                                        <CheckCircle2 className="h-3.5 w-3.5" />
                                        Laporkan Selesai
                                    </button>
                                )}
                        </>
                    ) : (
                        <>
                            <button
                                type="button"
                                onClick={() =>
                                    router.patch(
                                        `/tasks/${task.id}/pin`,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                                className={`inline-flex items-center gap-1 rounded-xl border px-3 py-1.5 text-xs font-bold ${
                                    task.is_pinned_note
                                        ? 'border-indigo-200 bg-indigo-50 text-navy hover:bg-indigo-100'
                                        : 'border-border-subtle bg-surface text-text-muted hover:text-text-primary'
                                }`}
                            >
                                {task.is_pinned_note ? (
                                    <>
                                        <PinOff className="h-3.5 w-3.5" />
                                        Lepas Note
                                    </>
                                ) : (
                                    <>
                                        <Pin className="h-3.5 w-3.5" />
                                        Tempel Note
                                    </>
                                )}
                            </button>
                            {task.status !== 'completed' && (
                                <button
                                    type="button"
                                    onClick={() => changeStatus('completed')}
                                    className="inline-flex items-center gap-1 rounded-xl bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-emerald-700"
                                >
                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                    Setujui Selesai
                                </button>
                            )}
                            {task.status !== 'revision' && (
                                <button
                                    type="button"
                                    onClick={() => changeStatus('revision')}
                                    className="inline-flex items-center gap-1 rounded-xl border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-bold text-amber-800 hover:bg-amber-100"
                                >
                                    <RotateCcw className="h-3.5 w-3.5" />
                                    Minta Revisi
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={() => {
                                    if (
                                        window.confirm(
                                            `Hapus tugas "${task.title}"?`,
                                        )
                                    ) {
                                        router.delete(`/tasks/${task.id}`, {
                                            preserveScroll: true,
                                        });
                                    }
                                }}
                                aria-label="Hapus tugas"
                                className="rounded-xl border border-rose-200 p-1.5 text-rose-600 hover:bg-rose-50"
                            >
                                <Trash2 className="h-4 w-4" />
                            </button>
                        </>
                    )}
                </div>
            </div>

            {/* Thread Feedback & Balasan Pesan Dua Arah */}
            <div className="mt-4 rounded-xl border border-border-subtle bg-surface-muted/50 p-3.5">
                <p className="mb-2.5 flex items-center gap-1.5 text-xs font-bold text-text-primary">
                    <MessageSquare className="h-3.5 w-3.5 text-navy" />
                    Feedback &amp; Balasan Pesan ({task.messages.length})
                </p>

                {task.messages.length > 0 && (
                    <div className="mb-3 space-y-2">
                        {task.messages.map((msg) => {
                            const isOwnerSide =
                                msg.sender_role === 'owner' ||
                                msg.sender_role === 'administrator';

                            return (
                                <div
                                    key={msg.id}
                                    className={`rounded-xl border px-3 py-2 text-xs ${
                                        isOwnerSide
                                            ? 'border-navy/20 bg-navy/5'
                                            : 'border-border-subtle bg-surface'
                                    }`}
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="font-bold text-text-primary">
                                            {msg.sender_name}{' '}
                                            <span
                                                className={`ml-1 rounded px-1.5 py-0.5 text-[9px] uppercase ${
                                                    isOwnerSide
                                                        ? 'bg-navy text-white'
                                                        : 'bg-slate-100 text-slate-700'
                                                }`}
                                            >
                                                {msg.sender_role_label}
                                            </span>
                                        </span>
                                        <span className="tabular-nums text-[10px] text-text-muted">
                                            {formatDateTime(msg.created_at)}
                                        </span>
                                    </div>
                                    <p className="mt-1 whitespace-pre-wrap text-text-primary">
                                        {msg.message}
                                    </p>
                                </div>
                            );
                        })}
                    </div>
                )}

                <form
                    onSubmit={sendFeedback}
                    className="flex flex-col gap-2 sm:flex-row"
                >
                    <input
                        type="text"
                        value={reply}
                        onChange={(e) => setReply(e.target.value)}
                        placeholder={
                            canAssign
                                ? 'Tulis balasan atau arahan untuk karyawan...'
                                : 'Tulis feedback hasil kerja, kendala, atau balasan pesan ke Owner...'
                        }
                        className="flex-1 rounded-xl border border-border-subtle bg-surface px-3.5 py-2 text-xs outline-none focus:border-navy"
                    />
                    <button
                        type="submit"
                        disabled={sending || !reply.trim()}
                        className="inline-flex items-center justify-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-50"
                    >
                        <Send className="h-3.5 w-3.5" />
                        Kirim Pesan
                    </button>
                </form>
            </div>
        </section>
    );
}
