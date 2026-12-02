import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    CheckCheck,
    CheckCircle2,
    MapPin,
    MessageSquare,
    Pin,
    PinOff,
    Plus,
    RefreshCw,
    RotateCcw,
    Search,
    Send,
    Trash2,
    X,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { isStaffNavigablePath } from '@/components/owner-note-widgets';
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
    selectedTaskId: number | null;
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

function formatClock(iso: string | null): string {
    if (!iso) {
        return '';
    }
    try {
        return new Date(iso).toLocaleTimeString('id-ID', {
            hour: '2-digit',
            minute: '2-digit',
        });
    } catch {
        return '';
    }
}

function getInitials(name: string): string {
    return name
        .split(' ')
        .filter(Boolean)
        .slice(0, 2)
        .map((p) => p[0]?.toUpperCase() ?? '')
        .join('');
}

function statusPillClass(s: TaskStatusCode): string {
    switch (s) {
        case 'completed':
            return 'border-emerald-200 bg-emerald-50 text-emerald-700';
        case 'submitted':
            return 'border-indigo-200 bg-indigo-50 text-navy';
        case 'in_progress':
            return 'border-sky-200 bg-sky-50 text-sky-700';
        case 'revision':
            return 'border-rose-200 bg-rose-50 text-rose-700';
        default:
            return 'border-amber-200 bg-amber-50 text-amber-800';
    }
}

function statusDotClass(s: TaskStatusCode): string {
    switch (s) {
        case 'completed':
            return 'bg-emerald-500';
        case 'submitted':
            return 'bg-indigo-600';
        case 'in_progress':
            return 'bg-sky-500';
        case 'revision':
            return 'bg-rose-500';
        default:
            return 'bg-amber-500';
    }
}

function priorityPillClass(p: TaskPriorityCode): string {
    if (p === 'urgent') return 'border-rose-200 bg-rose-50 text-rose-700';
    if (p === 'high') return 'border-amber-200 bg-amber-50 text-amber-800';
    return 'border-border-subtle bg-surface-muted text-text-muted';
}

export default function TasksIndex() {
    const {
        auth,
        tasks,
        selectedTaskId,
        canAssign,
        employees,
        todayDate,
        filters,
        stats,
        statuses,
        priorities,
        categories,
    } = usePage<TasksPageProps>().props;

    const isOwner = canAssign;
    const accentBg = isOwner ? 'bg-navy hover:bg-navy-hover' : 'bg-teal-700 hover:bg-teal-800';
    const bubbleMine = isOwner ? 'bg-navy text-white' : 'bg-teal-700 text-white';
    const activeRowClass = isOwner
        ? 'bg-indigo-50/75 border-l-[3px] border-l-navy'
        : 'bg-teal-50/75 border-l-[3px] border-l-teal-700';

    const [activeId, setActiveId] = useState<number | null>(
        selectedTaskId ?? (tasks[0]?.id ?? null),
    );
    const [mobileChatOpen, setMobileChatOpen] = useState<boolean>(
        Boolean(selectedTaskId),
    );
    const [searchText, setSearchText] = useState('');
    const [showCreateModal, setShowCreateModal] = useState(false);
    const [drafts, setDrafts] = useState<Record<number, string>>({});
    const [sending, setSending] = useState(false);
    const sendingRef = useRef(false);
    const selectNewestRef = useRef(false);
    const chatEndRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        if (selectedTaskId && tasks.some((t) => t.id === selectedTaskId)) {
            setActiveId(selectedTaskId);
            setMobileChatOpen(true);
        }
    }, [selectedTaskId]);

    useEffect(() => {
        if (selectNewestRef.current && tasks.length > 0) {
            setActiveId(tasks[0].id);
            setMobileChatOpen(true);
            selectNewestRef.current = false;
        }
    }, [tasks]);

    const filteredTasks = useMemo(() => {
        const q = searchText.trim().toLowerCase();
        if (!q) {
            return tasks;
        }
        return tasks.filter(
            (t) =>
                t.title.toLowerCase().includes(q) ||
                t.assignee_name.toLowerCase().includes(q) ||
                t.creator_name.toLowerCase().includes(q) ||
                (t.description ?? '').toLowerCase().includes(q) ||
                t.messages.some((m) => m.message.toLowerCase().includes(q)),
        );
    }, [tasks, searchText]);

    const activeTask = useMemo(
        () =>
            tasks.find((t) => t.id === activeId) ??
            filteredTasks[0] ??
            tasks[0] ??
            null,
        [tasks, filteredTasks, activeId],
    );

    const activeMessageCount = activeTask?.messages.length ?? 0;

    useEffect(() => {
        if (activeTask && chatEndRef.current) {
            chatEndRef.current.scrollIntoView({ behavior: 'smooth' });
        }
    }, [activeTask?.id, activeMessageCount]);

    // Auto-refresh pesan setiap 8 detik saat tab aktif
    useEffect(() => {
        const timer = window.setInterval(() => {
            if (
                document.visibilityState === 'visible' &&
                !showCreateModal &&
                !sendingRef.current
            ) {
                router.reload({
                    only: ['tasks', 'stats', 'pinnedNotes'],
                });
            }
        }, 8000);

        return () => window.clearInterval(timer);
    }, [showCreateModal]);

    const navigateFilter = (patch: Partial<TasksPageProps['filters']>) => {
        router.get(
            '/tasks',
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    const selectTask = (taskId: number) => {
        setActiveId(taskId);
        setMobileChatOpen(true);
    };

    const currentDraft = activeTask ? (drafts[activeTask.id] ?? '') : '';

    const setCurrentDraft = (val: string) => {
        if (!activeTask) return;
        setDrafts((prev) => ({ ...prev, [activeTask.id]: val }));
    };

    const sendChatMessage = (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        if (!activeTask || sending) return;
        const msg = currentDraft.trim();
        if (!msg) return;

        setSending(true);
        sendingRef.current = true;
        router.post(
            `/tasks/${activeTask.id}/messages`,
            { message: msg },
            {
                preserveScroll: true,
                onSuccess: () =>
                    setDrafts((prev) => ({ ...prev, [activeTask.id]: '' })),
                onFinish: () => {
                    setSending(false);
                    sendingRef.current = false;
                },
            },
        );
    };

    const changeStatus = (nextStatus: TaskStatusCode) => {
        if (!activeTask) return;
        const attachedNote =
            nextStatus === 'submitted' ? currentDraft.trim() : '';

        router.patch(
            `/tasks/${activeTask.id}/status`,
            { status: nextStatus, note: attachedNote || null },
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (attachedNote) {
                        setDrafts((prev) => ({ ...prev, [activeTask.id]: '' }));
                    }
                },
            },
        );
    };

    return (
        <>
            <Head title="Chat Tugas Harian" />

            <div className="space-y-3">
                {/* Bar Atas Tipis untuk Kembali & Statistik Ringkas */}
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2.5">
                        <Link
                            href={auth.user?.home_path ?? '/owner'}
                            className="rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-text-muted hover:text-text-primary"
                        >
                            ← Beranda
                        </Link>
                        <h1 className="text-lg font-bold tracking-tight text-text-primary sm:text-xl">
                            Chat Tugas Harian
                        </h1>
                        <span className="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-700">
                            <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" />
                            Live
                        </span>
                    </div>

                    <div className="flex items-center gap-2 text-xs">
                        <span className="hidden rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-muted sm:inline-block">
                            {stats.pending +
                                stats.in_progress +
                                stats.revision}{' '}
                            aktif · {stats.submitted} cek · {stats.completed}{' '}
                            selesai
                        </span>
                        <button
                            type="button"
                            onClick={() =>
                                router.reload({
                                    only: ['tasks', 'stats', 'pinnedNotes'],
                                })
                            }
                            aria-label="Muat ulang pesan"
                            className="rounded-xl border border-border-subtle bg-surface p-2 text-text-muted hover:border-navy hover:text-navy"
                        >
                            <RefreshCw className="h-3.5 w-3.5" />
                        </button>
                        {isOwner && (
                            <button
                                type="button"
                                onClick={() => setShowCreateModal(true)}
                                className="inline-flex items-center gap-1 rounded-xl bg-navy px-3.5 py-1.5 text-xs font-bold text-white hover:bg-navy-hover"
                            >
                                <Plus className="h-3.5 w-3.5" />
                                Buat Tugas
                            </button>
                        )}
                    </div>
                </div>

                {/* Split-Pane WhatsApp Layout */}
                <div className="grid min-h-[72vh] overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-[0_2px_10px_rgba(17,24,39,0.04)] lg:h-[calc(100vh-11.5rem)] lg:min-h-[540px] lg:grid-cols-12">
                    {/* PANEL KIRI: Daftar Obrolan Tugas */}
                    <aside
                        className={`flex flex-col border-r border-border-subtle bg-surface lg:col-span-4 lg:flex ${
                            mobileChatOpen ? 'hidden' : 'flex'
                        } min-h-0`}
                    >
                        {/* Search & Filter */}
                        <div className="space-y-2 border-b border-border-subtle p-3">
                            <div className="relative">
                                <Search className="absolute top-2.5 left-3 h-3.5 w-3.5 text-text-muted" />
                                <input
                                    type="search"
                                    value={searchText}
                                    onChange={(e) =>
                                        setSearchText(e.target.value)
                                    }
                                    placeholder="Cari tugas atau nama..."
                                    className="w-full rounded-xl border border-border-subtle bg-surface-muted/70 py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy focus:bg-surface"
                                />
                            </div>

                            <div className="flex flex-wrap items-center gap-1.5">
                                <button
                                    type="button"
                                    onClick={() =>
                                        navigateFilter({
                                            date: 'all',
                                            status: 'all',
                                        })
                                    }
                                    className={`rounded-lg px-2.5 py-1 text-[11px] font-semibold ${
                                        filters.date === 'all' &&
                                        filters.status === 'all'
                                            ? `${accentBg} text-white`
                                            : 'bg-surface-muted text-text-muted hover:text-text-primary'
                                    }`}
                                >
                                    Semua
                                </button>
                                <button
                                    type="button"
                                    onClick={() =>
                                        navigateFilter({ date: 'today' })
                                    }
                                    className={`rounded-lg px-2.5 py-1 text-[11px] font-semibold ${
                                        filters.date === 'today'
                                            ? `${accentBg} text-white`
                                            : 'bg-surface-muted text-text-muted hover:text-text-primary'
                                    }`}
                                >
                                    Hari Ini
                                </button>
                                <select
                                    value={filters.status}
                                    onChange={(e) =>
                                        navigateFilter({
                                            status: e.target.value,
                                        })
                                    }
                                    className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-primary outline-none focus:border-navy"
                                >
                                    <option value="all">Semua Status</option>
                                    {statuses.map((s) => (
                                        <option key={s.value} value={s.value}>
                                            {s.label}
                                        </option>
                                    ))}
                                </select>
                                {isOwner && (
                                    <select
                                        value={filters.assignee}
                                        onChange={(e) =>
                                            navigateFilter({
                                                assignee: e.target.value,
                                            })
                                        }
                                        className="rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-primary outline-none focus:border-navy"
                                    >
                                        <option value="all">Semua Staf</option>
                                        <option value="team">
                                            Semua Karyawan
                                        </option>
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

                        {/* List Thread */}
                        <div className="min-h-0 flex-1 divide-y divide-border-subtle overflow-y-auto">
                            {filteredTasks.length === 0 ? (
                                <div className="flex h-full flex-col items-center justify-center p-8 text-center text-xs text-text-muted">
                                    <MessageSquare className="mb-2 h-6 w-6 text-text-muted/60" />
                                    Belum ada obrolan tugas pada filter ini.
                                </div>
                            ) : (
                                filteredTasks.map((t) => {
                                    const selected = activeTask?.id === t.id;
                                    const lastMsg =
                                        t.messages.length > 0
                                            ? t.messages[t.messages.length - 1]
                                            : null;
                                    const peerName = isOwner
                                        ? t.assignee_name
                                        : t.creator_name;
                                    const lastTime = lastMsg
                                        ? formatClock(lastMsg.created_at)
                                        : t.task_date.slice(5);
                                    const previewText = lastMsg
                                        ? `${lastMsg.is_mine ? 'Anda: ' : `${lastMsg.sender_name}: `}${lastMsg.message}`
                                        : t.description || 'Belum ada balasan';

                                    return (
                                        <button
                                            key={t.id}
                                            type="button"
                                            onClick={() => selectTask(t.id)}
                                            className={`flex w-full items-start gap-3 px-3.5 py-3 text-left transition-colors ${
                                                selected
                                                    ? activeRowClass
                                                    : 'hover:bg-surface-muted/50'
                                            }`}
                                        >
                                            <div className="relative shrink-0">
                                                <div
                                                    className={`flex h-10 w-10 items-center justify-center rounded-full text-xs font-bold text-white ${
                                                        isOwner
                                                            ? 'bg-slate-700'
                                                            : 'bg-teal-700'
                                                    }`}
                                                >
                                                    {getInitials(peerName)}
                                                </div>
                                                <span
                                                    className={`absolute right-0 bottom-0 h-2.5 w-2.5 rounded-full ring-2 ring-surface ${statusDotClass(t.status)}`}
                                                />
                                            </div>

                                            <div className="min-w-0 flex-1">
                                                <div className="flex items-center justify-between gap-2">
                                                    <p className="truncate text-xs font-bold text-text-primary">
                                                        {t.title}
                                                    </p>
                                                    <span className="tabular-nums shrink-0 text-[10px] text-text-muted">
                                                        {lastTime}
                                                    </span>
                                                </div>

                                                <p className="mt-0.5 truncate text-[11px] text-text-muted">
                                                    {previewText}
                                                </p>

                                                <div className="mt-1.5 flex items-center justify-between gap-1.5">
                                                    <div className="flex items-center gap-1 overflow-hidden">
                                                        <span
                                                            className={`rounded border px-1.5 py-0.5 text-[9px] font-bold uppercase ${statusPillClass(t.status)}`}
                                                        >
                                                            {t.status_label}
                                                        </span>
                                                        <span className="truncate text-[10px] font-medium text-text-muted">
                                                            {peerName}
                                                        </span>
                                                        {t.is_pinned_note && (
                                                            <Pin className="h-3 w-3 shrink-0 text-navy" />
                                                        )}
                                                    </div>

                                                    {t.messages.length > 0 && (
                                                        <span
                                                            className={`tabular-nums rounded-full px-1.5 py-0.5 text-[10px] font-bold text-white ${
                                                                isOwner
                                                                    ? 'bg-navy'
                                                                    : 'bg-teal-700'
                                                            }`}
                                                        >
                                                            {t.messages.length}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                        </button>
                                    );
                                })
                            )}
                        </div>
                    </aside>

                    {/* PANEL KANAN: Ruang Chat Utama */}
                    <section
                        className={`flex min-h-0 flex-col bg-[#F3F5F9] lg:col-span-8 lg:flex ${
                            mobileChatOpen ? 'flex' : 'hidden'
                        }`}
                    >
                        {!activeTask ? (
                            <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
                                <MessageSquare className="mb-2 h-8 w-8 text-text-muted/50" />
                                <p className="text-sm font-bold text-text-primary">
                                    Pilih tugas di sebelah kiri
                                </p>
                                <p className="mt-1 text-xs text-text-muted">
                                    Klik salah satu tugas untuk mulai chat dan
                                    memperbarui status kerja.
                                </p>
                            </div>
                        ) : (
                            <>
                                {/* Header Chat Sticky */}
                                <header className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle bg-surface px-4 py-3">
                                    <div className="flex min-w-0 items-center gap-2.5">
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setMobileChatOpen(false)
                                            }
                                            aria-label="Kembali ke daftar tugas"
                                            className="rounded-xl border border-border-subtle p-1.5 text-text-primary hover:bg-surface-muted lg:hidden"
                                        >
                                            <ArrowLeft className="h-4 w-4" />
                                        </button>

                                        <div
                                            className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-xs font-bold text-white ${
                                                isOwner
                                                    ? 'bg-slate-800'
                                                    : 'bg-teal-700'
                                            }`}
                                        >
                                            {getInitials(
                                                isOwner
                                                    ? activeTask.assignee_name
                                                    : activeTask.creator_name,
                                            )}
                                        </div>

                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <h2 className="truncate text-sm font-bold text-text-primary">
                                                    {activeTask.title}
                                                </h2>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[9px] font-bold uppercase ${statusPillClass(activeTask.status)}`}
                                                >
                                                    {activeTask.status_label}
                                                </span>
                                            </div>
                                            <p className="truncate text-[11px] text-text-muted">
                                                {isOwner
                                                    ? `Untuk: ${activeTask.assignee_name}`
                                                    : `Dari: ${activeTask.creator_name}`}
                                                {activeTask.due_time
                                                    ? ` · Batas ${activeTask.due_time} WIB`
                                                    : ''}
                                            </p>
                                        </div>
                                    </div>

                                    {/* Tombol Aksi Status langsung di Header Chat */}
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {activeTask.source_label &&
                                            (isOwner ||
                                                isStaffNavigablePath(
                                                    activeTask.source_path,
                                                )) &&
                                            activeTask.source_path && (
                                                <Link
                                                    href={
                                                        activeTask.source_path
                                                    }
                                                    className="inline-flex items-center gap-1 rounded-lg border border-teal-200 bg-teal-50 px-2 py-1 text-[11px] font-semibold text-teal-800 hover:bg-teal-100"
                                                >
                                                    <MapPin className="h-3 w-3" />
                                                    {activeTask.source_label}
                                                </Link>
                                            )}

                                        {!isOwner ? (
                                            <>
                                                {activeTask.status !==
                                                    'in_progress' &&
                                                    activeTask.status !==
                                                        'completed' && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                changeStatus(
                                                                    'in_progress',
                                                                )
                                                            }
                                                            className="rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-[11px] font-bold text-sky-700 hover:bg-sky-100"
                                                        >
                                                            Kerjakan
                                                        </button>
                                                    )}
                                                {activeTask.status !==
                                                    'submitted' &&
                                                    activeTask.status !==
                                                        'completed' && (
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                changeStatus(
                                                                    'submitted',
                                                                )
                                                            }
                                                            className="inline-flex items-center gap-1 rounded-lg bg-teal-700 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-teal-800"
                                                        >
                                                            <CheckCircle2 className="h-3 w-3" />
                                                            Selesai
                                                        </button>
                                                    )}
                                            </>
                                        ) : (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        router.patch(
                                                            `/tasks/${activeTask.id}/pin`,
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                    className={`inline-flex items-center gap-1 rounded-lg border px-2 py-1 text-[11px] font-bold ${
                                                        activeTask.is_pinned_note
                                                            ? 'border-indigo-200 bg-indigo-50 text-navy'
                                                            : 'border-border-subtle bg-surface text-text-muted hover:text-text-primary'
                                                    }`}
                                                >
                                                    {activeTask.is_pinned_note ? (
                                                        <>
                                                            <PinOff className="h-3 w-3" />
                                                            Lepas
                                                        </>
                                                    ) : (
                                                        <>
                                                            <Pin className="h-3 w-3" />
                                                            Pin
                                                        </>
                                                    )}
                                                </button>
                                                {activeTask.status !==
                                                    'completed' && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            changeStatus(
                                                                'completed',
                                                            )
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-700"
                                                    >
                                                        <CheckCircle2 className="h-3 w-3" />
                                                        Setujui
                                                    </button>
                                                )}
                                                {activeTask.status !==
                                                    'revision' && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            changeStatus(
                                                                'revision',
                                                            )
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1 text-[11px] font-bold text-amber-800 hover:bg-amber-100"
                                                    >
                                                        <RotateCcw className="h-3 w-3" />
                                                        Revisi
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        if (
                                                            window.confirm(
                                                                `Hapus tugas "${activeTask.title}"?`,
                                                            )
                                                        ) {
                                                            router.delete(
                                                                `/tasks/${activeTask.id}`,
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            );
                                                        }
                                                    }}
                                                    aria-label="Hapus tugas"
                                                    className="rounded-lg border border-rose-200 p-1.5 text-rose-600 hover:bg-rose-50"
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </button>
                                            </>
                                        )}
                                    </div>
                                </header>

                                {/* Area Bubble Obrolan */}
                                <div
                                    className="min-h-0 flex-1 space-y-3 overflow-y-auto p-4"
                                    style={{
                                        backgroundImage:
                                            'radial-gradient(#DFE3EC 1px, transparent 1px)',
                                        backgroundSize: '18px 18px',
                                    }}
                                >
                                    {/* Pil Tanggal & Kategori */}
                                    <div className="flex justify-center">
                                        <span className="rounded-full border border-border-subtle bg-surface/95 px-3 py-1 text-[10px] font-semibold text-text-muted shadow-2xs">
                                            {activeTask.task_date} ·{' '}
                                            {activeTask.category_label}
                                        </span>
                                    </div>

                                    {/* Kartu Instruksi Tugas Awal (Pinned Brief Bubble) */}
                                    <div className="mx-auto max-w-xl rounded-2xl border border-indigo-200/70 bg-surface p-3.5 shadow-2xs">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <span className="text-[11px] font-bold text-navy">
                                                Instruksi {activeTask.creator_name}
                                            </span>
                                            <span
                                                className={`rounded border px-1.5 py-0.5 text-[9px] font-bold uppercase ${priorityPillClass(activeTask.priority)}`}
                                            >
                                                {activeTask.priority_label}
                                            </span>
                                        </div>
                                        <p className="mt-1 text-xs font-bold text-text-primary">
                                            {activeTask.title}
                                        </p>
                                        {activeTask.description && (
                                            <p className="mt-1 whitespace-pre-wrap text-xs leading-relaxed text-text-muted">
                                                {activeTask.description}
                                            </p>
                                        )}
                                    </div>

                                    {/* Stream Pesan WhatsApp Style */}
                                    {activeTask.messages.length === 0 ? (
                                        <div className="py-6 text-center text-xs text-text-muted">
                                            Belum ada pesan. Tulis pesan atau
                                            laporan di bawah.
                                        </div>
                                    ) : (
                                        activeTask.messages.map((msg) => {
                                            if (
                                                msg.message_type ===
                                                'status_update'
                                            ) {
                                                return (
                                                    <div
                                                        key={msg.id}
                                                        className="flex justify-center"
                                                    >
                                                        <div className="max-w-md rounded-xl border border-emerald-200/80 bg-emerald-50/90 px-3.5 py-2 text-center text-xs text-emerald-950 shadow-2xs">
                                                            <p className="text-[10px] font-bold text-emerald-800">
                                                                {
                                                                    msg.sender_name
                                                                }{' '}
                                                                ·{' '}
                                                                {formatClock(
                                                                    msg.created_at,
                                                                )}
                                                            </p>
                                                            <p className="mt-0.5 whitespace-pre-wrap">
                                                                {msg.message}
                                                            </p>
                                                        </div>
                                                    </div>
                                                );
                                            }

                                            return (
                                                <div
                                                    key={msg.id}
                                                    className={`flex ${
                                                        msg.is_mine
                                                            ? 'justify-end'
                                                            : 'justify-start'
                                                    }`}
                                                >
                                                    <div
                                                        className={`max-w-[84%] rounded-2xl px-3.5 py-2.5 shadow-[0_1px_2px_rgba(17,24,39,0.06)] sm:max-w-[70%] ${
                                                            msg.is_mine
                                                                ? `${bubbleMine} rounded-br-sm`
                                                                : 'rounded-bl-sm border border-border-subtle bg-surface text-text-primary'
                                                        }`}
                                                    >
                                                        {!msg.is_mine && (
                                                            <p className="mb-0.5 text-[11px] font-bold text-navy">
                                                                {
                                                                    msg.sender_name
                                                                }{' '}
                                                                <span className="font-normal text-text-muted">
                                                                    (
                                                                    {
                                                                        msg.sender_role_label
                                                                    }
                                                                    )
                                                                </span>
                                                            </p>
                                                        )}

                                                        <p className="whitespace-pre-wrap text-[13px] leading-relaxed">
                                                            {msg.message}
                                                        </p>

                                                        <div
                                                            className={`mt-1 flex items-center justify-end gap-1 text-[10px] ${
                                                                msg.is_mine
                                                                    ? 'text-white/75'
                                                                    : 'text-text-muted'
                                                            }`}
                                                        >
                                                            <span className="tabular-nums">
                                                                {formatClock(
                                                                    msg.created_at,
                                                                )}
                                                            </span>
                                                            {msg.is_mine && (
                                                                <CheckCheck className="h-3.5 w-3.5" />
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>
                                            );
                                        })
                                    )}

                                    <div ref={chatEndRef} />
                                </div>

                                {/* Kolom Ketik Pesan (WhatsApp Composer) */}
                                <form
                                    onSubmit={sendChatMessage}
                                    className="flex items-end gap-2 border-t border-border-subtle bg-surface p-3"
                                >
                                    <textarea
                                        rows={1}
                                        value={currentDraft}
                                        onChange={(e) =>
                                            setCurrentDraft(e.target.value)
                                        }
                                        onKeyDown={(e) => {
                                            if (
                                                e.key === 'Enter' &&
                                                !e.shiftKey
                                            ) {
                                                e.preventDefault();
                                                sendChatMessage();
                                            }
                                        }}
                                        placeholder="Tulis pesan... (Enter untuk kirim)"
                                        className="max-h-28 min-h-[38px] flex-1 resize-none rounded-2xl border border-border-subtle bg-surface-muted/60 px-3.5 py-2 text-xs text-text-primary outline-none focus:border-navy focus:bg-surface"
                                    />
                                    <button
                                        type="submit"
                                        disabled={
                                            sending || !currentDraft.trim()
                                        }
                                        className={`inline-flex h-[38px] shrink-0 items-center gap-1.5 rounded-2xl px-4 text-xs font-bold text-white disabled:opacity-50 ${accentBg}`}
                                    >
                                        <Send className="h-3.5 w-3.5" />
                                        <span className="hidden sm:inline">
                                            Kirim
                                        </span>
                                    </button>
                                </form>
                            </>
                        )}
                    </section>
                </div>
            </div>

            {isOwner && showCreateModal && (
                <CreateTaskModal
                    employees={employees}
                    categories={categories}
                    priorities={priorities}
                    todayDate={todayDate}
                    onCreated={() => {
                        selectNewestRef.current = true;
                        setShowCreateModal(false);
                    }}
                    onClose={() => setShowCreateModal(false)}
                />
            )}
        </>
    );
}

function CreateTaskModal({
    employees,
    categories,
    priorities,
    todayDate,
    onCreated,
    onClose,
}: {
    employees: Array<{ id: number; name: string; role_label: string }>;
    categories: Array<{ value: string; label: string }>;
    priorities: Array<{ value: TaskPriorityCode; label: string }>;
    todayDate: string;
    onCreated: () => void;
    onClose: () => void;
}) {
    const form = useForm({
        title: '',
        description: '',
        assigned_to: '' as string,
        category: 'operasional',
        priority: 'normal' as TaskPriorityCode,
        task_date: todayDate,
        due_time: '17:00',
        is_pinned_note: false,
        source_path: '/tasks',
        source_label: 'Chat Tugas',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            assigned_to:
                data.assigned_to === '' ? null : Number(data.assigned_to),
        }));
        form.post('/tasks', {
            onSuccess: () => {
                form.reset('title', 'description');
                onCreated();
            },
        });
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <div className="w-full max-w-lg rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6">
                <div className="mb-4 flex items-center justify-between">
                    <h2 className="text-base font-bold text-text-primary">
                        Buat Tugas Baru
                    </h2>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl p-1 text-text-muted hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <form onSubmit={submit} className="space-y-3.5">
                    <div>
                        <label className="mb-1 block text-xs font-semibold">
                            Judul Tugas *
                        </label>
                        <input
                            type="text"
                            required
                            value={form.data.title}
                            onChange={(e) =>
                                form.setData('title', e.target.value)
                            }
                            placeholder="Contoh: Packing order Shopee pagi"
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                        {form.errors.title && (
                            <p className="mt-1 text-[11px] text-danger">
                                {form.errors.title}
                            </p>
                        )}
                    </div>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Penerima
                            </label>
                            <select
                                value={form.data.assigned_to}
                                onChange={(e) =>
                                    form.setData('assigned_to', e.target.value)
                                }
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs font-semibold outline-none focus:border-navy"
                            >
                                <option value="">Semua Karyawan</option>
                                {employees.map((emp) => (
                                    <option key={emp.id} value={String(emp.id)}>
                                        {emp.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Prioritas
                            </label>
                            <select
                                value={form.data.priority}
                                onChange={(e) =>
                                    form.setData(
                                        'priority',
                                        e.target.value as TaskPriorityCode,
                                    )
                                }
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs font-semibold outline-none focus:border-navy"
                            >
                                {priorities.map((p) => (
                                    <option key={p.value} value={p.value}>
                                        {p.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    <div className="grid gap-3 sm:grid-cols-3">
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Kategori
                            </label>
                            <select
                                value={form.data.category}
                                onChange={(e) =>
                                    form.setData('category', e.target.value)
                                }
                                className="w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy"
                            >
                                {categories.map((cat) => (
                                    <option key={cat.value} value={cat.value}>
                                        {cat.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Tanggal
                            </label>
                            <input
                                type="date"
                                required
                                value={form.data.task_date}
                                onChange={(e) =>
                                    form.setData('task_date', e.target.value)
                                }
                                className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Batas Jam
                            </label>
                            <input
                                type="time"
                                value={form.data.due_time}
                                onChange={(e) =>
                                    form.setData('due_time', e.target.value)
                                }
                                className="w-full rounded-xl border border-border-subtle px-3 py-2 text-xs outline-none focus:border-navy"
                            />
                        </div>
                    </div>

                    <div>
                        <label className="mb-1 block text-xs font-semibold">
                            Instruksi
                        </label>
                        <textarea
                            rows={3}
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                            placeholder="Tulis detail instruksi..."
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2 text-xs outline-none focus:border-navy"
                        />
                    </div>

                    <label className="flex cursor-pointer items-center gap-2 rounded-xl border border-teal-200/80 bg-teal-50/60 px-3 py-2 text-xs">
                        <input
                            type="checkbox"
                            checked={form.data.is_pinned_note}
                            onChange={(e) =>
                                form.setData('is_pinned_note', e.target.checked)
                            }
                            className="h-4 w-4 accent-teal-700"
                        />
                        <span className="font-semibold text-teal-950">
                            Tempel di atas halaman Karyawan
                        </span>
                    </label>

                    <div className="flex justify-end gap-2 pt-1">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={form.processing}
                            className="rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            Kirim
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
