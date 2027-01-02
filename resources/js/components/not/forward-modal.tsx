import { router } from "@inertiajs/react";
import { Check, Forward, Lock, Search, Users, X } from "lucide-react";
import { useMemo, useState } from "react";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import type { QuickAssigneeOption } from "@/types";

export type ForwardTarget = {
    id: number;
    title: string;
    assignee_name: string;
    is_private?: boolean;
    is_system_room?: boolean;
    room_kind?: "system" | "direct" | "group" | "task";
    is_group?: boolean;
};

/**
 * Teruskan satu pesan seperti di WhatsApp: ke NOT lain yang sudah ada,
 * dan atau ke orang tertentu lewat satu NOT pribadi baru.
 */
export function ForwardModal({
    taskId,
    messageId,
    preview,
    targets,
    people,
    currentUserId,
    onClose,
}: {
    taskId: number;
    messageId: number;
    preview: string;
    targets: ForwardTarget[];
    people: QuickAssigneeOption[];
    currentUserId?: number | null;
    onClose: () => void;
}) {
    const [search, setSearch] = useState("");
    const [taskIds, setTaskIds] = useState<number[]>([]);
    const [userIds, setUserIds] = useState<number[]>([]);
    const [openPrivate, setOpenPrivate] = useState(true);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    useModalBehavior(true, onClose);

    const q = search.trim().toLowerCase();
    const shownTasks = useMemo(
        () =>
            targets
                .filter((t) => t.id !== taskId)
                .filter(
                    (t) =>
                        !q ||
                        t.title.toLowerCase().includes(q) ||
                        t.assignee_name.toLowerCase().includes(q),
                ),
        [targets, taskId, q],
    );
    const shownPeople = useMemo(
        () =>
            people
                .filter((p) => p.id !== currentUserId)
                .filter(
                    (p) =>
                        !q ||
                        p.name.toLowerCase().includes(q) ||
                        p.role_label.toLowerCase().includes(q),
                ),
        [people, currentUserId, q],
    );
    const shownGroups = useMemo(
        () =>
            shownTasks.filter(
                (t) =>
                    t.is_system_room ||
                    t.room_kind === "group" ||
                    Boolean(t.is_group),
            ),
        [shownTasks],
    );
    const shownRegularTasks = useMemo(
        () =>
            shownTasks.filter(
                (t) =>
                    !t.is_system_room &&
                    t.room_kind !== "group" &&
                    !t.is_group,
            ),
        [shownTasks],
    );
    const total = taskIds.length + userIds.length;

    const flip = (list: number[], id: number) =>
        list.includes(id) ? list.filter((v) => v !== id) : [...list, id];

    const submit = () => {
        if (total === 0 || sending) return;
        setSending(true);
        setError(null);
        router.post(
            `/tasks/${taskId}/messages/${messageId}/forward`,
            {
                task_ids: taskIds,
                user_ids: userIds,
                open_private:
                    openPrivate &&
                    taskIds.length === 0 &&
                    userIds.length === 1,
            },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: (page) => {
                    const errs = (page.props.errors ?? {}) as Record<
                        string,
                        string
                    >;
                    const first = Object.values(errs)[0];
                    if (first) {
                        setError(first);
                        return;
                    }
                    onClose();
                },
                onError: (errs) =>
                    setError(
                        Object.values(errs)[0] ??
                            "Pesan gagal diteruskan. Coba lagi.",
                    ),
                onFinish: () => setSending(false),
            },
        );
    };

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/50 sm:items-center sm:p-4"
            onClick={onClose}
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-label="Teruskan pesan"
                onClick={(e) => e.stopPropagation()}
                className="flex max-h-[88dvh] w-full max-w-md flex-col overflow-hidden rounded-t-[12px] border border-border-subtle bg-surface shadow-lg sm:rounded-[12px]"
            >
                <div className="flex items-center justify-between gap-2 border-b border-border-subtle px-4 py-3">
                    <h2 className="inline-flex items-center gap-2 text-sm font-semibold text-text-primary">
                        <Forward className="h-4 w-4 text-navy" />
                        Teruskan pesan
                    </h2>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <div className="border-b border-border-subtle bg-surface-muted/50 px-4 py-2.5">
                    <p className="line-clamp-2 border-l-2 border-navy/40 pl-2.5 text-xs text-text-primary/80">
                        {preview}
                    </p>
                </div>

                <div className="relative px-4 pt-3">
                    <Search className="pointer-events-none absolute top-1/2 left-7 mt-1.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                    <input
                        type="search"
                        autoFocus
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Cari NOT atau nama orang..."
                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface-muted/60 pr-3 pl-8 text-[13px] outline-none focus:border-navy focus:bg-surface"
                    />
                </div>

                <div className="min-h-0 flex-1 overflow-y-auto px-2 py-2">
                    {shownPeople.length > 0 && (
                        <Section
                            title="Kirim ke orang"
                            hint="Masuk ke chat personal masing-masing (seperti WA)"
                        >
                            {shownPeople.map((p) => (
                                <Row
                                    key={`u${p.id}`}
                                    on={userIds.includes(p.id)}
                                    onToggle={() =>
                                        setUserIds((l) => flip(l, p.id))
                                    }
                                    avatar={
                                        <RolePersonAvatar
                                            variant={
                                                p.role_label === "Owner"
                                                    ? "owner"
                                                    : "karyawan"
                                            }
                                            avatarUrl={p.avatar_url}
                                            preset={p.avatar_preset}
                                            size="sm"
                                        />
                                    }
                                    title={p.name}
                                    subtitle={p.role_label}
                                />
                            ))}
                        </Section>
                    )}

                    {shownGroups.length > 0 && (
                        <Section
                            title="Grup Chat"
                            hint="Semua tim & grup yang sudah ada"
                        >
                            {shownGroups.map((t) => (
                                <Row
                                    key={`g${t.id}`}
                                    on={taskIds.includes(t.id)}
                                    onToggle={() =>
                                        setTaskIds((l) => flip(l, t.id))
                                    }
                                    avatar={
                                        <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-indigo-100 text-navy">
                                            <Users className="h-3.5 w-3.5" />
                                        </span>
                                    }
                                    title={t.title}
                                    subtitle={
                                        t.is_system_room
                                            ? "Semua tim · Grup Utama"
                                            : `Grup · ${t.assignee_name}`
                                    }
                                />
                            ))}
                        </Section>
                    )}

                    <Section
                        title="Kirim ke NOT"
                        hint="Tugas & chat lainnya"
                    >
                        {shownRegularTasks.length === 0 ? (
                            <p className="px-3 py-3 text-center text-[11px] text-text-muted">
                                Tidak ada NOT lain yang cocok.
                            </p>
                        ) : (
                            shownRegularTasks.map((t) => (
                                <Row
                                    key={`t${t.id}`}
                                    on={taskIds.includes(t.id)}
                                    onToggle={() =>
                                        setTaskIds((l) => flip(l, t.id))
                                    }
                                    avatar={
                                        <span
                                            className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-full ${
                                                t.is_private
                                                    ? "bg-violet-100 text-violet-700"
                                                    : "bg-sky-100 text-sky-700"
                                            }`}
                                        >
                                            {t.is_private ? (
                                                <Lock className="h-3.5 w-3.5" />
                                            ) : (
                                                <Users className="h-3.5 w-3.5" />
                                            )}
                                        </span>
                                    }
                                    title={t.title}
                                    subtitle={
                                        t.is_private
                                            ? `Pribadi · ${t.assignee_name}`
                                            : "Semua tim"
                                    }
                                />
                            ))
                        )}
                    </Section>
                </div>

                {error && (
                    <p className="border-t border-rose-200 bg-rose-50 px-4 py-2 text-[11px] font-semibold text-rose-700">
                        {error}
                    </p>
                )}

                {taskIds.length === 0 && userIds.length === 1 && (
                    <label className="flex cursor-pointer items-center gap-2 border-t border-border-subtle bg-indigo-50/60 px-4 py-2 text-xs text-text-primary">
                        <input
                            type="checkbox"
                            checked={openPrivate}
                            onChange={(e) => setOpenPrivate(e.target.checked)}
                            className="accent-navy"
                        />
                        <span>Langsung buka chat personal setelah dikirim</span>
                    </label>
                )}

                <div className="flex items-center justify-between gap-2 border-t border-border-subtle px-4 py-3">
                    <span className="text-[11px] text-text-muted">
                        {total === 0
                            ? "Pilih tujuan, boleh lebih dari satu"
                            : `${total} tujuan dipilih`}
                    </span>
                    <button
                        type="button"
                        onClick={submit}
                        disabled={total === 0 || sending}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-4 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-50"
                    >
                        <Forward className="h-4 w-4" />
                        {sending ? "Meneruskan..." : "Teruskan"}
                    </button>
                </div>
            </div>
        </div>
    );
}

function Section({
    title,
    hint,
    children,
}: {
    title: string;
    hint: string;
    children: React.ReactNode;
}) {
    return (
        <div className="mb-2">
            <div className="flex items-baseline justify-between gap-2 px-2.5 pt-1 pb-1.5">
                <span className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                    {title}
                </span>
                <span className="text-[11px] text-text-muted">{hint}</span>
            </div>
            <ul>{children}</ul>
        </div>
    );
}

function Row({
    on,
    onToggle,
    avatar,
    title,
    subtitle,
}: {
    on: boolean;
    onToggle: () => void;
    avatar: React.ReactNode;
    title: string;
    subtitle: string;
}) {
    return (
        <li>
            <button
                type="button"
                onClick={onToggle}
                aria-pressed={on}
                className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left ${
                    on ? "bg-indigo-50" : "hover:bg-surface-muted/70"
                }`}
            >
                {avatar}
                <span className="min-w-0 flex-1">
                    <span className="block truncate text-xs font-semibold text-text-primary">
                        {title}
                    </span>
                    <span className="block truncate text-[11px] text-text-muted">
                        {subtitle}
                    </span>
                </span>
                <span
                    aria-hidden
                    className={`flex h-5 w-5 shrink-0 items-center justify-center rounded-full border ${
                        on
                            ? "border-navy bg-navy text-white"
                            : "border-border-subtle bg-surface"
                    }`}
                >
                    {on && <Check className="h-3.5 w-3.5" />}
                </span>
            </button>
        </li>
    );
}
