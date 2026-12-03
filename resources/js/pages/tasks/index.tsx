import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Camera,
    CheckCheck,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    CopyPlus,
    Download,
    ExternalLink,
    FileText,
    MapPin,
    MessageCircle,
    MessageSquare,
    Paperclip,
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
import { LiveCameraModal } from '@/components/live-camera-modal';
import {
    AssigneePicker,
    isStaffNavigablePath,
    RolePersonAvatar,
} from '@/components/owner-note-widgets';
import type {
    QuickAssigneeOption,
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
    sender_avatar_url?: string | null;
    sender_avatar_preset?: string | null;
    is_mine: boolean;
    message: string;
    message_type: string;
    attachment_url: string | null;
    attachment_name: string | null;
    attachment_mime: string | null;
    attachment_size: number | null;
    attachment_is_image: boolean;
    is_proof: boolean;
    is_daily_note: boolean;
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
    creator_avatar_url?: string | null;
    creator_avatar_preset?: string | null;
    assigned_to: number | null;
    assignee_name: string;
    assignee_avatar_url?: string | null;
    assignee_avatar_preset?: string | null;
    submitted_at: string | null;
    completed_at: string | null;
    created_at: string | null;
    attachments_count: number;
    proof_count: number;
    unread_count: number;
    messages: TaskMessageRow[];
};

type TasksPageProps = SharedProps & {
    tasks: TaskRow[];
    selectedTaskId: number | null;
    canAssign: boolean;
    employees: QuickAssigneeOption[];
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
    errors?: Record<string, string>;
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

function formatBytes(bytes: number | null | undefined): string {
    const n = Number(bytes ?? 0);
    if (!n) return '';
    if (n < 1024) return `${n} B`;
    if (n < 1024 * 1024) return `${Math.round(n / 1024)} KB`;
    return `${(n / (1024 * 1024)).toFixed(1)} MB`;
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
        errors = {},
    } = usePage<TasksPageProps>().props;

    const isOwner = canAssign;
    const accentBg = isOwner
        ? 'bg-navy hover:bg-navy-hover'
        : 'bg-teal-700 hover:bg-teal-800';
    const bubbleMine = isOwner
        ? 'bg-navy text-white'
        : 'bg-teal-700 text-white';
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
    const [cameraOpen, setCameraOpen] = useState(false);
    const [drafts, setDrafts] = useState<Record<number, string>>({});
    const [draftFiles, setDraftFiles] = useState<Record<number, File | null>>(
        {},
    );
    const [markAsProof, setMarkAsProof] = useState<Record<number, boolean>>({});
    const [markAsDailyNote, setMarkAsDailyNote] = useState<
        Record<number, boolean>
    >({});
    const [lightbox, setLightbox] = useState<{
        url: string;
        name: string;
    } | null>(null);
    const [draggingFile, setDraggingFile] = useState(false);
    const [sending, setSending] = useState(false);
    const [locallyReadMsgId, setLocallyReadMsgId] = useState<
        Record<number, number>
    >({});
    const sendingRef = useRef(false);
    const selectNewestRef = useRef(false);
    const leftListRef = useRef<HTMLDivElement | null>(null);
    const chatEndRef = useRef<HTMLDivElement | null>(null);
    const fileInputRef = useRef<HTMLInputElement | null>(null);

    useEffect(() => {
        if (selectedTaskId && tasks.some((t) => t.id === selectedTaskId)) {
            setActiveId(selectedTaskId);
            setMobileChatOpen(true);
        }
    }, [selectedTaskId, tasks]);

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
                !lightbox &&
                !cameraOpen &&
                !sendingRef.current
            ) {
                router.reload({
                    only: ['tasks', 'stats', 'pinnedNotes'],
                });
            }
        }, 8000);

        return () => window.clearInterval(timer);
    }, [showCreateModal, lightbox, cameraOpen]);

    const currentFile = activeTask ? (draftFiles[activeTask.id] ?? null) : null;
    const currentFilePreviewUrl = useMemo(() => {
        if (!currentFile || !currentFile.type.startsWith('image/')) {
            return null;
        }
        return URL.createObjectURL(currentFile);
    }, [currentFile]);

    useEffect(() => {
        return () => {
            if (currentFilePreviewUrl) {
                URL.revokeObjectURL(currentFilePreviewUrl);
            }
        };
    }, [currentFilePreviewUrl]);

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

        const targetTask = tasks.find((item) => item.id === taskId);
        if (targetTask && targetTask.unread_count > 0) {
            const maxId =
                targetTask.messages[targetTask.messages.length - 1]?.id ?? 0;
            setLocallyReadMsgId((prev) => ({
                ...prev,
                [taskId]: Math.max(prev[taskId] ?? 0, maxId),
            }));
            router.post(
                `/tasks/${taskId}/read`,
                {},
                {
                    preserveState: true,
                    preserveScroll: true,
                    only: ['tasks', 'navStats'],
                },
            );
        }
    };

    const currentDraft = activeTask ? (drafts[activeTask.id] ?? '') : '';
    const isProofChecked = activeTask
        ? (markAsProof[activeTask.id] ?? (!isOwner && Boolean(currentFile)))
        : false;
    const isDailyNoteChecked = activeTask
        ? (markAsDailyNote[activeTask.id] ?? false)
        : false;

    const setCurrentDraft = (val: string) => {
        if (!activeTask) return;
        setDrafts((prev) => ({ ...prev, [activeTask.id]: val }));
    };

    const handlePickedFile = (file: File | null) => {
        if (!activeTask) return;
        setDraftFiles((prev) => ({ ...prev, [activeTask.id]: file }));
        if (file && !isOwner) {
            setMarkAsProof((prev) => ({ ...prev, [activeTask.id]: true }));
        }
    };

    const clearComposerAttachment = () => {
        if (!activeTask) return;
        setDraftFiles((prev) => ({ ...prev, [activeTask.id]: null }));
        setMarkAsProof((prev) => ({ ...prev, [activeTask.id]: false }));
        if (fileInputRef.current) fileInputRef.current.value = '';
    };

    const sendChatMessage = (e?: React.FormEvent) => {
        if (e) e.preventDefault();
        if (!activeTask || sending) return;
        const msg = currentDraft.trim();
        if (!msg && !currentFile) return;

        setSending(true);
        sendingRef.current = true;
        router.post(
            `/tasks/${activeTask.id}/messages`,
            {
                message: msg,
                attachment: currentFile,
                is_proof: Boolean(currentFile && isProofChecked),
                is_daily_note: Boolean(isOwner && isDailyNoteChecked),
            },
            {
                forceFormData: Boolean(currentFile),
                preserveScroll: true,
                onSuccess: () => {
                    setDrafts((prev) => ({ ...prev, [activeTask.id]: '' }));
                    setMarkAsDailyNote((prev) => ({
                        ...prev,
                        [activeTask.id]: false,
                    }));
                    clearComposerAttachment();
                    leftListRef.current?.scrollTo({
                        top: 0,
                        behavior: 'smooth',
                    });
                },
                onFinish: () => {
                    setSending(false);
                    sendingRef.current = false;
                },
            },
        );
    };

    const changeStatus = (
        nextStatus: TaskStatusCode,
        includeAttachment = false,
    ) => {
        if (!activeTask || sending) return;
        const attachedNote =
            nextStatus === 'submitted' ? currentDraft.trim() : '';
        const attachedFile =
            includeAttachment || nextStatus === 'submitted' ? currentFile : null;

        setSending(true);
        sendingRef.current = true;

        const onDone = {
            preserveScroll: true,
            onSuccess: () => {
                if (attachedNote) {
                    setDrafts((prev) => ({ ...prev, [activeTask.id]: '' }));
                }
                if (attachedFile) {
                    clearComposerAttachment();
                }
            },
            onFinish: () => {
                setSending(false);
                sendingRef.current = false;
            },
        };

        if (attachedFile) {
            router.post(
                `/tasks/${activeTask.id}/status`,
                {
                    _method: 'patch',
                    status: nextStatus,
                    note: attachedNote || null,
                    attachment: attachedFile,
                },
                {
                    forceFormData: true,
                    ...onDone,
                },
            );
            return;
        }

        router.patch(
            `/tasks/${activeTask.id}/status`,
            { status: nextStatus, note: attachedNote || null },
            onDone,
        );
    };

    return (
        <>
            <Head title="Chat" />

            <div className="space-y-3">
                {/* Bar Atas */}
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2.5">
                        <Link
                            href={auth.user?.home_path ?? '/owner'}
                            className="rounded-xl border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-text-muted hover:text-text-primary"
                        >
                            ← Beranda
                        </Link>
                        <h1 className="text-lg font-bold tracking-tight text-text-primary sm:text-xl">
                            Chat
                        </h1>
                        <span className="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-700">
                            <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" />
                            Live
                        </span>
                    </div>

                    <div className="flex flex-wrap items-center gap-2 text-xs">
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
                                className="inline-flex items-center gap-1 rounded-xl bg-navy px-3 py-1.5 text-xs font-bold text-white hover:bg-navy-hover sm:px-3.5"
                            >
                                <Plus className="h-3.5 w-3.5" />
                                Buat Tugas
                            </button>
                        )}
                    </div>
                </div>

                {/* Split-Pane WhatsApp Layout */}
                <div className="grid h-[calc(100dvh-13rem)] min-h-[420px] max-h-[680px] overflow-hidden rounded-2xl border border-border-subtle bg-surface shadow-[0_2px_10px_rgba(17,24,39,0.04)] sm:h-[calc(100dvh-11.5rem)] lg:h-[calc(100vh-11.5rem)] lg:min-h-[540px] lg:max-h-none lg:grid-cols-12">
                    {/* PANEL KIRI: Daftar Obrolan Tugas */}
                    <aside
                        className={`flex min-h-0 flex-col border-r border-border-subtle bg-surface lg:col-span-4 lg:flex ${
                            mobileChatOpen ? 'hidden' : 'flex'
                        }`}
                    >
                        <div className="space-y-2 border-b border-border-subtle p-3">
                            <div className="relative">
                                <Search className="absolute top-2.5 left-3 h-3.5 w-3.5 text-text-muted" />
                                <input
                                    type="search"
                                    value={searchText}
                                    onChange={(e) =>
                                        setSearchText(e.target.value)
                                    }
                                    placeholder="Cari tugas, staf, atau bukti..."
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
                                                {emp.email
                                                    ? ` (${emp.email})`
                                                    : ''}
                                            </option>
                                        ))}
                                    </select>
                                )}
                            </div>
                        </div>

                        <div
                            ref={leftListRef}
                            className="min-h-0 flex-1 divide-y divide-border-subtle overflow-y-auto"
                        >
                            {filteredTasks.length === 0 ? (
                                <div className="flex h-full flex-col items-center justify-center p-8 text-center text-xs text-text-muted">
                                    <MessageSquare className="mb-2 h-6 w-6 text-text-muted/60" />
                                    Belum ada tugas pada filter ini.
                                </div>
                            ) : (
                                filteredTasks.map((t) => {
                                    const selected = activeTask?.id === t.id;
                                    const lastMsg =
                                        t.messages.length > 0
                                            ? t.messages[t.messages.length - 1]
                                            : null;
                                    const latestMsgId = lastMsg?.id ?? 0;
                                    const hasLocallyRead =
                                        (locallyReadMsgId[t.id] ?? 0) >=
                                        latestMsgId;
                                    const incomingUnread = hasLocallyRead
                                        ? 0
                                        : t.unread_count;
                                    const peerVariant:
                                        | 'owner'
                                        | 'karyawan'
                                        | 'team' = isOwner
                                        ? t.assigned_to === null
                                            ? 'team'
                                            : 'karyawan'
                                        : 'owner';
                                    const lastTime = lastMsg
                                        ? formatClock(lastMsg.created_at)
                                        : t.task_date.slice(5);
                                    const previewText = lastMsg
                                        ? `${lastMsg.is_mine ? 'Anda: ' : `${lastMsg.sender_name}: `}${lastMsg.message}`
                                        : t.description || 'Belum ada pesan';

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
                                            <RolePersonAvatar
                                                variant={peerVariant}
                                                avatarUrl={
                                                    isOwner
                                                        ? t.assignee_avatar_url
                                                        : t.creator_avatar_url
                                                }
                                                preset={
                                                    isOwner
                                                        ? t.assignee_avatar_preset
                                                        : t.creator_avatar_preset
                                                }
                                                size="md"
                                                dotClass={statusDotClass(
                                                    t.status,
                                                )}
                                                title={
                                                    isOwner
                                                        ? `Untuk ${t.assignee_name}`
                                                        : `Dari ${t.creator_name}`
                                                }
                                            />

                                            <div className="min-w-0 flex-1">
                                                <div className="flex items-center justify-between gap-2">
                                                    <p className="truncate text-xs font-bold text-text-primary">
                                                        {t.title}
                                                    </p>
                                                    <span className="tabular-nums shrink-0 text-[10px] text-text-muted">
                                                        {lastTime}
                                                    </span>
                                                </div>

                                                <p className="mt-0.5 truncate text-[10px] font-semibold text-navy">
                                                    {isOwner
                                                        ? `Owner → ${t.assignee_name}`
                                                        : `Dari ${t.creator_name}`}
                                                </p>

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
                                                        {t.proof_count > 0 && (
                                                            <span className="inline-flex items-center gap-0.5 rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[9px] font-bold text-emerald-700">
                                                                <Paperclip className="h-2.5 w-2.5" />
                                                                {t.proof_count}{' '}
                                                                bukti
                                                            </span>
                                                        )}
                                                        {t.is_pinned_note && (
                                                            <Pin className="h-3 w-3 shrink-0 text-navy" />
                                                        )}
                                                    </div>

                                                    {incomingUnread > 0 && (
                                                        <span
                                                            title={`${incomingUnread} chat masuk belum dibaca`}
                                                            className={`tabular-nums inline-flex shrink-0 items-center gap-1 rounded-full px-1.5 py-0.5 text-[10px] font-bold text-white ${
                                                                isOwner
                                                                    ? 'bg-navy'
                                                                    : 'bg-teal-700'
                                                            }`}
                                                        >
                                                            <MessageCircle className="h-3 w-3" />
                                                            {incomingUnread}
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

                    {/* PANEL KANAN: Ruang Chat Utama (mendukung Drag & Drop file) */}
                    <section
                        onDragOver={(e) => {
                            if (!activeTask) return;
                            e.preventDefault();
                            if (!draggingFile) setDraggingFile(true);
                        }}
                        onDragLeave={(e) => {
                            if (!e.currentTarget.contains(e.relatedTarget as Node)) {
                                setDraggingFile(false);
                            }
                        }}
                        onDrop={(e) => {
                            e.preventDefault();
                            setDraggingFile(false);
                            const dropped = e.dataTransfer.files?.[0] ?? null;
                            if (dropped && activeTask) {
                                handlePickedFile(dropped);
                            }
                        }}
                        className={`relative flex min-h-0 flex-col bg-[#F3F5F9] lg:col-span-8 lg:flex ${
                            mobileChatOpen ? 'flex' : 'hidden'
                        }`}
                    >
                        {draggingFile && (
                            <div className="pointer-events-none absolute inset-3 z-30 flex flex-col items-center justify-center rounded-2xl border-2 border-dashed border-navy bg-indigo-50/90 text-center">
                                <Paperclip className="mb-2 h-7 w-7 text-navy" />
                                <p className="text-sm font-bold text-navy">
                                    Lepaskan file atau foto di sini
                                </p>
                                <p className="text-xs text-text-muted">
                                    JPG, PNG, WEBP, PDF, Word, Excel (maks. 10 MB)
                                </p>
                            </div>
                        )}
                        {!activeTask ? (
                            <div className="flex flex-1 flex-col items-center justify-center p-8 text-center">
                                <MessageSquare className="mb-2 h-8 w-8 text-text-muted/50" />
                                <p className="text-sm font-bold text-text-primary">
                                    Pilih tugas di sebelah kiri
                                </p>
                                <p className="mt-1 text-xs text-text-muted">
                                    Kirim arahan, foto bukti kerja, atau dokumen
                                    langsung dari ruang chat.
                                </p>
                            </div>
                        ) : (
                            <>
                                {/* Header Chat */}
                                <header className="flex flex-col gap-2 border-b border-border-subtle bg-surface px-3.5 py-2.5 sm:flex-row sm:items-center sm:justify-between sm:px-4 sm:py-3">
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

                                        <RolePersonAvatar
                                            variant={
                                                isOwner
                                                    ? activeTask.assigned_to ===
                                                      null
                                                        ? 'team'
                                                        : 'karyawan'
                                                    : 'owner'
                                            }
                                            avatarUrl={
                                                isOwner
                                                    ? activeTask.assignee_avatar_url
                                                    : activeTask.creator_avatar_url
                                            }
                                            preset={
                                                isOwner
                                                    ? activeTask.assignee_avatar_preset
                                                    : activeTask.creator_avatar_preset
                                            }
                                            size="md"
                                        />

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
                                                    ? `Owner → Untuk: ${activeTask.assignee_name}`
                                                    : `Dari Owner (${activeTask.creator_name}) → ${activeTask.assignee_name}`}
                                                {activeTask.due_time
                                                    ? ` · Batas ${activeTask.due_time} WIB`
                                                    : ''}
                                                {activeTask.attachments_count > 0
                                                    ? ` · ${activeTask.attachments_count} lampiran`
                                                    : ''}
                                            </p>
                                        </div>
                                    </div>

                                    {/* Aksi Header */}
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
                                                    <span className="hidden sm:inline">
                                                        {
                                                            activeTask.source_label
                                                        }
                                                    </span>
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
                                                                    true,
                                                                )
                                                            }
                                                            className="inline-flex items-center gap-1 rounded-lg bg-teal-700 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-teal-800"
                                                        >
                                                            <CheckCircle2 className="h-3 w-3" />
                                                            {currentFile
                                                                ? 'Selesai + Bukti'
                                                                : 'Selesai'}
                                                        </button>
                                                    )}
                                            </>
                                        ) : (
                                            <>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        router.post(
                                                            `/tasks/${activeTask.id}/repeat-today`,
                                                        )
                                                    }
                                                    title="Ulangi tugas ini untuk hari ini"
                                                    className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                >
                                                    <CopyPlus className="h-3 w-3" />
                                                    Ulangi
                                                </button>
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

                                {/* Area Bubble Chat */}
                                <div
                                    className="min-h-0 flex-1 space-y-3 overflow-y-auto p-3.5 sm:p-4"
                                    style={{
                                        backgroundImage:
                                            'radial-gradient(#DFE3EC 1px, transparent 1px)',
                                        backgroundSize: '18px 18px',
                                    }}
                                >
                                    <div className="flex justify-center">
                                        <span className="rounded-full border border-border-subtle bg-surface/95 px-3 py-1 text-[10px] font-semibold text-text-muted shadow-2xs">
                                            {activeTask.task_date} ·{' '}
                                            {activeTask.category_label}
                                        </span>
                                    </div>

                                    {/* Kartu Instruksi Awal */}
                                    <div className="mx-auto max-w-xl rounded-2xl border border-indigo-200/70 bg-surface p-3.5 shadow-2xs">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <span className="inline-flex items-center gap-2 text-[11px] font-bold text-navy">
                                                <RolePersonAvatar
                                                    variant="owner"
                                                    avatarUrl={
                                                        activeTask.creator_avatar_url
                                                    }
                                                    preset={
                                                        activeTask.creator_avatar_preset
                                                    }
                                                    size="xs"
                                                />
                                                Instruksi{' '}
                                                {activeTask.creator_name}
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

                                    {/* Pesan & Lampiran */}
                                    {activeTask.messages.length === 0 ? (
                                        <div className="py-6 text-center text-xs text-text-muted">
                                            Belum ada pesan. Kirim arahan, foto
                                            bukti, atau dokumen di bawah.
                                        </div>
                                    ) : (
                                        activeTask.messages.map((msg) => {
                                            const senderVariant:
                                                | 'owner'
                                                | 'karyawan' =
                                                msg.sender_role === 'owner'
                                                    ? 'owner'
                                                    : 'karyawan';

                                            if (
                                                msg.message_type ===
                                                'status_update'
                                            ) {
                                                return (
                                                    <div
                                                        key={msg.id}
                                                        className="flex justify-center"
                                                    >
                                                        <div className="max-w-md rounded-2xl border border-emerald-200/80 bg-emerald-50/95 px-3.5 py-2.5 text-center text-xs text-emerald-950 shadow-2xs">
                                                            <div className="flex items-center justify-center gap-1.5 text-[10px] font-bold text-emerald-800">
                                                                <RolePersonAvatar
                                                                    variant={
                                                                        senderVariant
                                                                    }
                                                                    avatarUrl={
                                                                        msg.sender_avatar_url
                                                                    }
                                                                    preset={
                                                                        msg.sender_avatar_preset
                                                                    }
                                                                    size="xs"
                                                                />
                                                                <span>
                                                                    {
                                                                        msg.sender_name
                                                                    }{' '}
                                                                    ({msg.sender_role_label})
                                                                    ·{' '}
                                                                    {formatClock(
                                                                        msg.created_at,
                                                                    )}
                                                                </span>
                                                                {msg.is_proof && (
                                                                    <span className="rounded bg-emerald-700 px-1.5 py-0.5 text-[9px] text-white uppercase">
                                                                        Bukti
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <p className="mt-1 whitespace-pre-wrap">
                                                                {msg.message}
                                                            </p>
                                                            {msg.attachment_url && (
                                                                <div className="mt-2">
                                                                    <AttachmentBlock
                                                                        msg={msg}
                                                                        mine={false}
                                                                        onZoom={(
                                                                            url,
                                                                            name,
                                                                        ) =>
                                                                            setLightbox(
                                                                                {
                                                                                    url,
                                                                                    name,
                                                                                },
                                                                            )
                                                                        }
                                                                    />
                                                                </div>
                                                            )}
                                                        </div>
                                                    </div>
                                                );
                                            }

                                            return (
                                                <div
                                                    key={msg.id}
                                                    className={`flex items-end gap-2 ${
                                                        msg.is_mine
                                                            ? 'justify-end'
                                                            : 'justify-start'
                                                    }`}
                                                >
                                                    {!msg.is_mine && (
                                                        <RolePersonAvatar
                                                            variant={
                                                                senderVariant
                                                            }
                                                            avatarUrl={
                                                                msg.sender_avatar_url
                                                            }
                                                            preset={
                                                                msg.sender_avatar_preset
                                                            }
                                                            size="sm"
                                                            title={`${msg.sender_name} (${msg.sender_role_label})`}
                                                        />
                                                    )}
                                                    <div
                                                        className={`max-w-[82%] rounded-2xl px-3.5 py-2.5 shadow-[0_1px_2px_rgba(17,24,39,0.06)] sm:max-w-[70%] ${
                                                            msg.is_mine
                                                                ? `${bubbleMine} rounded-br-sm`
                                                                : 'rounded-bl-sm border border-border-subtle bg-surface text-text-primary'
                                                        } ${
                                                            msg.is_daily_note
                                                                ? 'ring-2 ring-amber-400/70'
                                                                : ''
                                                        }`}
                                                    >
                                                        {(!msg.is_mine ||
                                                            msg.is_daily_note ||
                                                            msg.is_proof) && (
                                                            <div className="mb-1 flex flex-wrap items-center gap-1.5">
                                                                {!msg.is_mine && (
                                                                    <span className="text-[11px] font-bold text-navy">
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
                                                                    </span>
                                                                )}
                                                                {msg.is_daily_note && (
                                                                    <span
                                                                        className={`inline-flex items-center gap-0.5 rounded px-1.5 py-0.5 text-[9px] font-bold uppercase ${
                                                                            msg.is_mine
                                                                                ? 'bg-amber-300 text-slate-900'
                                                                                : 'bg-amber-100 text-amber-900'
                                                                        }`}
                                                                    >
                                                                        <Pin className="h-2.5 w-2.5" />
                                                                        Note
                                                                    </span>
                                                                )}
                                                                {msg.is_proof && (
                                                                    <span
                                                                        className={`rounded px-1.5 py-0.5 text-[9px] font-bold uppercase ${
                                                                            msg.is_mine
                                                                                ? 'bg-emerald-400/25 text-white'
                                                                                : 'bg-emerald-100 text-emerald-800'
                                                                        }`}
                                                                    >
                                                                        Bukti
                                                                        Kerja
                                                                    </span>
                                                                )}
                                                            </div>
                                                        )}

                                                        {msg.attachment_url && (
                                                            <div className="mb-1.5">
                                                                <AttachmentBlock
                                                                    msg={msg}
                                                                    mine={
                                                                        msg.is_mine
                                                                    }
                                                                    onZoom={(
                                                                        url,
                                                                        name,
                                                                    ) =>
                                                                        setLightbox(
                                                                            {
                                                                                url,
                                                                                name,
                                                                            },
                                                                        )
                                                                    }
                                                                />
                                                            </div>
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
                                                    {msg.is_mine && (
                                                        <RolePersonAvatar
                                                            variant={
                                                                senderVariant
                                                            }
                                                            avatarUrl={
                                                                msg.sender_avatar_url
                                                            }
                                                            preset={
                                                                msg.sender_avatar_preset
                                                            }
                                                            size="sm"
                                                            title={`Anda (${msg.sender_role_label})`}
                                                        />
                                                    )}
                                                </div>
                                            );
                                        })
                                    )}

                                    <div ref={chatEndRef} />
                                </div>

                                {/* Pratinjau File Terpilih + Pesan Error */}
                                {(errors.attachment || errors.message) && (
                                    <div className="border-t border-rose-200 bg-rose-50 px-3.5 py-2 text-[11px] font-semibold text-rose-700">
                                        {errors.attachment || errors.message}
                                    </div>
                                )}

                                {currentFile && (
                                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle bg-surface-muted/70 px-3.5 py-2">
                                        <div className="flex min-w-0 items-center gap-2.5">
                                            {currentFilePreviewUrl ? (
                                                <img
                                                    src={currentFilePreviewUrl}
                                                    alt={currentFile.name}
                                                    className="h-10 w-10 shrink-0 rounded-lg border border-border-subtle object-cover"
                                                />
                                            ) : (
                                                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface text-navy">
                                                    <FileText className="h-5 w-5" />
                                                </span>
                                            )}
                                            <div className="min-w-0">
                                                <p className="truncate text-xs font-bold text-text-primary">
                                                    {currentFile.name}
                                                </p>
                                                <p className="text-[10px] text-text-muted">
                                                    {formatBytes(
                                                        currentFile.size,
                                                    )}
                                                </p>
                                            </div>
                                        </div>

                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <label className="flex cursor-pointer items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-primary">
                                                <input
                                                    type="checkbox"
                                                    checked={isProofChecked}
                                                    onChange={(e) =>
                                                        setMarkAsProof(
                                                            (prev) => ({
                                                                ...prev,
                                                                [activeTask.id]:
                                                                    e.target
                                                                        .checked,
                                                            }),
                                                        )
                                                    }
                                                    className="accent-teal-700"
                                                />
                                                Bukti
                                            </label>

                                            {!isOwner &&
                                                activeTask.status !==
                                                    'completed' && (
                                                    <button
                                                        type="button"
                                                        disabled={sending}
                                                        onClick={() =>
                                                            changeStatus(
                                                                'submitted',
                                                                true,
                                                            )
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-emerald-700"
                                                    >
                                                        <CheckCircle2 className="h-3 w-3" />
                                                        Kirim &amp; Selesai
                                                    </button>
                                                )}

                                            <button
                                                type="button"
                                                onClick={
                                                    clearComposerAttachment
                                                }
                                                aria-label="Hapus lampiran"
                                                className="rounded-lg p-1 text-text-muted hover:bg-surface hover:text-rose-600"
                                            >
                                                <X className="h-4 w-4" />
                                            </button>
                                        </div>
                                    </div>
                                )}

                                {/* Composer WhatsApp (Kamera Live, File, Note, Teks, Kirim) */}
                                <form
                                    onSubmit={sendChatMessage}
                                    className="flex flex-col gap-2 border-t border-border-subtle bg-surface p-2.5 sm:flex-row sm:items-end sm:p-3"
                                >
                                    <input
                                        ref={fileInputRef}
                                        type="file"
                                        accept=".pdf,.doc,.docx,.xls,.xlsx,.csv,.txt,image/jpeg,image/png,image/webp"
                                        className="hidden"
                                        onChange={(e) =>
                                            handlePickedFile(
                                                e.target.files?.[0] ?? null,
                                            )
                                        }
                                    />

                                    <div className="flex flex-wrap items-center gap-1.5 sm:shrink-0">
                                        <button
                                            type="button"
                                            onClick={() => setCameraOpen(true)}
                                            title="Buka Kamera Live (Depan & Belakang)"
                                            aria-label="Kamera Live"
                                            className="inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border border-teal-200 bg-teal-50/80 px-2.5 text-[11px] font-bold text-teal-800 hover:bg-teal-100 sm:h-[38px]"
                                        >
                                            <Camera className="h-3.5 w-3.5" />
                                            <span>Kamera</span>
                                        </button>

                                        <button
                                            type="button"
                                            onClick={() =>
                                                fileInputRef.current?.click()
                                            }
                                            title="Lampirkan Dokumen atau Gambar (PDF, Word, Excel, JPG, PNG)"
                                            aria-label="Lampirkan File"
                                            className="inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border border-border-subtle bg-surface-muted/60 px-2.5 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy sm:h-[38px]"
                                        >
                                            <Paperclip className="h-3.5 w-3.5" />
                                            <span>File</span>
                                        </button>

                                        {isOwner && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setMarkAsDailyNote(
                                                        (prev) => ({
                                                            ...prev,
                                                            [activeTask.id]:
                                                                !isDailyNoteChecked,
                                                        }),
                                                    )
                                                }
                                                title="Tandai pesan sebagai Note / Arahan"
                                                className={`inline-flex h-[34px] shrink-0 items-center gap-1 rounded-xl border px-2.5 text-[11px] font-bold sm:h-[38px] ${
                                                    isDailyNoteChecked
                                                        ? 'border-amber-400 bg-amber-50 text-amber-900'
                                                        : 'border-border-subtle bg-surface-muted/60 text-text-muted hover:text-text-primary'
                                                }`}
                                            >
                                                <Pin className="h-3.5 w-3.5" />
                                                <span>Note</span>
                                            </button>
                                        )}
                                    </div>

                                    <div className="flex min-w-0 flex-1 items-end gap-1.5">
                                        <textarea
                                            rows={1}
                                            value={currentDraft}
                                            onChange={(e) =>
                                                setCurrentDraft(e.target.value)
                                            }
                                            onPaste={(e) => {
                                                const img = Array.from(
                                                    e.clipboardData?.files ??
                                                        [],
                                                ).find((f) =>
                                                    f.type.startsWith('image/'),
                                                );
                                                if (img) {
                                                    e.preventDefault();
                                                    handlePickedFile(img);
                                                }
                                            }}
                                            onKeyDown={(e) => {
                                                if (
                                                    e.key === 'Enter' &&
                                                    !e.shiftKey
                                                ) {
                                                    e.preventDefault();
                                                    sendChatMessage();
                                                }
                                            }}
                                            placeholder={
                                                isOwner && isDailyNoteChecked
                                                    ? 'Tulis arahan / note...'
                                                    : 'Ketik pesan, paste foto, atau seret file...'
                                            }
                                            className="max-h-28 min-h-[38px] min-w-0 flex-1 resize-none rounded-2xl border border-border-subtle bg-surface-muted/60 px-3.5 py-2 text-xs text-text-primary outline-none focus:border-navy focus:bg-surface"
                                        />

                                        <button
                                            type="submit"
                                            disabled={
                                                sending ||
                                                (!currentDraft.trim() &&
                                                    !currentFile)
                                            }
                                            className={`inline-flex h-[38px] shrink-0 items-center gap-1.5 rounded-2xl px-3.5 text-xs font-bold text-white disabled:opacity-50 sm:px-4 ${accentBg}`}
                                        >
                                            <Send className="h-3.5 w-3.5" />
                                            <span>Kirim</span>
                                        </button>
                                    </div>
                                </form>
                            </>
                        )}
                    </section>
                </div>
            </div>

            {/* Lightbox Zoom Foto */}
            {lightbox && (
                <div
                    className="fixed inset-0 z-50 flex flex-col items-center justify-center bg-slate-950/85 p-4"
                    onClick={() => setLightbox(null)}
                >
                    <div
                        className="mb-3 flex w-full max-w-3xl items-center justify-between text-white"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <span className="truncate text-xs font-semibold">
                            {lightbox.name}
                        </span>
                        <div className="flex items-center gap-2">
                            <a
                                href={`${lightbox.url}?download=1`}
                                className="inline-flex items-center gap-1 rounded-lg bg-white/15 px-3 py-1.5 text-xs font-bold hover:bg-white/25"
                            >
                                <Download className="h-3.5 w-3.5" />
                                Unduh
                            </a>
                            <button
                                type="button"
                                onClick={() => setLightbox(null)}
                                className="rounded-lg bg-white/15 p-1.5 hover:bg-white/25"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>
                    </div>
                    <img
                        src={lightbox.url}
                        alt={lightbox.name}
                        onClick={(e) => e.stopPropagation()}
                        className="max-h-[82vh] max-w-full rounded-xl object-contain shadow-2xl"
                    />
                </div>
            )}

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

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title={
                    isOwner
                        ? 'Kamera Lampiran Tugas'
                        : 'Kamera Live Bukti Kerja'
                }
                onCapture={(file) => handlePickedFile(file)}
            />
        </>
    );
}

function AttachmentBlock({
    msg,
    mine,
    onZoom,
}: {
    msg: TaskMessageRow;
    mine: boolean;
    onZoom: (url: string, name: string) => void;
}) {
    if (!msg.attachment_url) {
        return null;
    }

    const displayName = msg.attachment_name || 'Lampiran';

    if (msg.attachment_is_image) {
        return (
            <button
                type="button"
                onClick={() => onZoom(msg.attachment_url!, displayName)}
                className="group relative block overflow-hidden rounded-xl border border-black/10"
            >
                <img
                    src={msg.attachment_url}
                    alt={displayName}
                    className="max-h-56 w-full max-w-[260px] object-cover transition-transform group-hover:scale-[1.02]"
                />
                <span className="absolute right-2 bottom-2 rounded bg-slate-950/65 px-2 py-0.5 text-[10px] font-semibold text-white">
                    Perbesar
                </span>
            </button>
        );
    }

    const isPdf = msg.attachment_mime === 'application/pdf';

    return (
        <div
            className={`flex items-center justify-between gap-2.5 rounded-xl border p-2.5 text-xs ${
                mine
                    ? 'border-white/20 bg-white/10 text-white'
                    : 'border-border-subtle bg-surface-muted/70 text-text-primary'
            }`}
        >
            <div className="flex min-w-0 items-center gap-2">
                <span
                    className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg ${
                        mine ? 'bg-white/15 text-white' : 'bg-white text-navy'
                    }`}
                >
                    <FileText className="h-4 w-4" />
                </span>
                <div className="min-w-0">
                    <p className="truncate font-semibold">{displayName}</p>
                    {msg.attachment_size ? (
                        <p
                            className={`text-[10px] ${
                                mine ? 'text-white/75' : 'text-text-muted'
                            }`}
                        >
                            {formatBytes(msg.attachment_size)}
                        </p>
                    ) : null}
                </div>
            </div>

            <div className="flex shrink-0 items-center gap-1">
                {isPdf && (
                    <a
                        href={msg.attachment_url}
                        target="_blank"
                        rel="noreferrer"
                        aria-label="Buka PDF"
                        className={`rounded-lg p-1.5 ${
                            mine ? 'hover:bg-white/20' : 'hover:bg-surface'
                        }`}
                    >
                        <ExternalLink className="h-3.5 w-3.5" />
                    </a>
                )}
                <a
                    href={`${msg.attachment_url}?download=1`}
                    aria-label="Unduh file"
                    className={`rounded-lg p-1.5 ${
                        mine ? 'hover:bg-white/20' : 'hover:bg-surface'
                    }`}
                >
                    <Download className="h-3.5 w-3.5" />
                </a>
            </div>
        </div>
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
    employees: QuickAssigneeOption[];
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
        is_pinned_note: true,
        source_path: '/tasks',
        source_label: 'Chat',
        attachment: null as File | null,
    });
    const [cameraOpen, setCameraOpen] = useState(false);
    const [showOptions, setShowOptions] = useState(false);
    const modalFileRef = useRef<HTMLInputElement | null>(null);

    const submit = (e: React.FormEvent) => {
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
            onSuccess: () => {
                form.reset('title', 'description', 'attachment');
                if (modalFileRef.current) modalFileRef.current.value = '';
                onCreated();
            },
        });
    };

    const noteError = form.errors.title || form.errors.description;

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/50 p-0 backdrop-blur-[2px] sm:items-center sm:p-4"
            role="dialog"
            aria-modal="true"
        >
            <div className="fixed inset-0" onClick={onClose} />
            <div className="relative z-10 max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-t-3xl border border-border-subtle bg-surface p-5 shadow-2xl sm:rounded-2xl sm:p-6">
                <div className="mb-4 flex items-center justify-between">
                    <h2 className="text-base font-bold text-text-primary">
                        Buat Tugas &amp; Note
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
                    <AssigneePicker
                        assignees={employees}
                        value={form.data.assigned_to}
                        onChange={(val) => form.setData('assigned_to', val)}
                    />

                    <div>
                        <label
                            htmlFor="create-task-note"
                            className="mb-1 block text-xs font-semibold text-text-primary"
                        >
                            Tulis Note / Tugas *
                        </label>
                        <textarea
                            id="create-task-note"
                            rows={3}
                            autoFocus
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                            placeholder="Contoh: Packing order Shopee + kirim foto bukti resi..."
                            className="w-full rounded-xl border border-border-subtle px-3.5 py-2.5 text-xs outline-none focus:border-navy"
                        />
                        {noteError && (
                            <p className="mt-1 text-[11px] text-danger">
                                {noteError}
                            </p>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-1">
                            {priorities.map((p) => {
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
                            ref={modalFileRef}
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
                                onClick={() => modalFileRef.current?.click()}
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
                                            if (modalFileRef.current) {
                                                modalFileRef.current.value = '';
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
                                        placeholder="Otomatis dari baris pertama catatan"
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
                            disabled={
                                form.processing ||
                                (!form.data.description.trim() &&
                                    !form.data.title.trim() &&
                                    !form.data.attachment)
                            }
                            className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            <Send className="h-3.5 w-3.5" />
                            Kirim
                        </button>
                    </div>
                </form>
            </div>

            <LiveCameraModal
                open={cameraOpen}
                onClose={() => setCameraOpen(false)}
                title="Kamera Lampiran Tugas"
                onCapture={(file) => form.setData('attachment', file)}
            />
        </div>
    );
}
