import { router } from "@inertiajs/react";
import { MessageSquare, Pin, PinOff, StickyNote } from "lucide-react";
import { useMemo, useState } from "react";
import { RolePersonAvatar } from "@/components/owner-note-widgets";
import { RichMessage } from "./rich-message";

export type NoteRow = {
    key: string;
    kind: "message" | "pinned";
    message_id: number | null;
    task_id: number;
    task_title: string;
    text: string;
    attachment_name: string | null;
    sender_id: number | null;
    sender_name: string;
    sender_role: string;
    sender_role_label: string;
    sender_avatar_url?: string | null;
    sender_avatar_preset?: string | null;
    created_at: string | null;
};

function wibDate(iso: string | null): string {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return new Intl.DateTimeFormat("en-CA", {
        timeZone: "Asia/Jakarta",
        year: "numeric",
        month: "2-digit",
        day: "2-digit",
    }).format(d);
}

function dayHeading(day: string, today: string): string {
    if (!day) return "Tanpa tanggal";
    if (day === today) return "Hari ini";
    const t = new Date(`${today}T00:00:00Z`);
    if (!Number.isNaN(t.getTime())) {
        t.setUTCDate(t.getUTCDate() - 1);
        if (day === t.toISOString().slice(0, 10)) return "Kemarin";
    }
    const target = new Date(`${day}T00:00:00Z`);
    if (Number.isNaN(target.getTime())) return day;
    return target.toLocaleDateString("id-ID", {
        weekday: "long",
        day: "numeric",
        month: "long",
        year: "numeric",
        timeZone: "UTC",
    });
}

function clock(iso: string | null): string {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return d.toLocaleTimeString("id-ID", {
        hour: "2-digit",
        minute: "2-digit",
        timeZone: "Asia/Jakarta",
    });
}

export function NotesFeed({
    notes,
    today,
    search,
    isOwner,
    currentUserId,
    onOpen,
}: {
    notes: NoteRow[];
    today: string;
    search: string;
    isOwner: boolean;
    currentUserId: number | null;
    onOpen: (taskId: number, messageId: number | null) => void;
}) {
    const [unpinningId, setUnpinningId] = useState<number | null>(null);
    const groups = useMemo(() => {
        const q = search.trim().toLowerCase();
        const filtered = q
            ? notes.filter(
                  (n) =>
                      n.text.toLowerCase().includes(q) ||
                      n.task_title.toLowerCase().includes(q) ||
                      n.sender_name.toLowerCase().includes(q),
              )
            : notes;

        const map = new Map<string, NoteRow[]>();
        for (const n of filtered) {
            const day = wibDate(n.created_at);
            map.set(day, [...(map.get(day) ?? []), n]);
        }
        return Array.from(map.entries());
    }, [notes, search]);

    if (groups.length === 0) {
        return (
            <div className="flex h-full flex-col items-center justify-center p-8 text-center">
                <StickyNote className="mb-2 h-7 w-7 text-amber-500/70" />
                <p className="text-sm font-semibold text-text-primary">
                    {search ? "Note tidak ditemukan" : "Belum ada Note"}
                </p>
                <p className="mt-1 max-w-xs text-xs leading-relaxed text-text-muted">
                    Saat mengirim chat, tekan tombol <b>Note</b> di samping
                    kolom pesan. Pesan itu akan tersimpan di sini supaya mudah
                    dicari lagi.
                </p>
            </div>
        );
    }

    return (
        <div className="pb-4">
            {groups.map(([day, rows]) => (
                <section key={day}>
                    <h3 className="sticky top-0 z-10 border-b border-border-subtle bg-surface px-3.5 py-2 text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                        {dayHeading(day, today)}
                    </h3>
                    <ul className="divide-y divide-border-subtle">
                        {rows.map((n) => {
                            const canUnpin =
                                n.kind === "message" &&
                                n.message_id !== null &&
                                (isOwner || n.sender_id === currentUserId);
                            return (
                                <li key={n.key} className="px-3.5 py-3">
                                    <div className="flex items-start gap-2.5">
                                        <RolePersonAvatar
                                            variant={
                                                n.sender_role === "owner"
                                                    ? "owner"
                                                    : "karyawan"
                                            }
                                            avatarUrl={n.sender_avatar_url}
                                            preset={n.sender_avatar_preset}
                                            size="sm"
                                        />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-x-1.5 gap-y-0.5">
                                                <span className="text-xs font-semibold text-text-primary">
                                                    {n.sender_name}
                                                </span>
                                                <span className="text-[11px] text-text-muted">
                                                    {n.sender_role_label} ·{" "}
                                                    {clock(n.created_at)}
                                                </span>
                                                {n.kind === "pinned" && (
                                                    <span className="inline-flex items-center gap-0.5 rounded bg-indigo-50 px-1.5 py-0.5 text-[10px] font-semibold text-navy">
                                                        <Pin className="h-2.5 w-2.5" />
                                                        Ditempel
                                                    </span>
                                                )}
                                            </div>

                                            <div className="mt-1.5 rounded-xl border border-amber-200/80 bg-amber-50/60 px-3 py-2 text-text-primary">
                                                <RichMessage
                                                    text={n.text}
                                                    collapseAfter={8}
                                                />
                                                {n.attachment_name && (
                                                    <p className="mt-1.5 truncate text-[11px] text-text-muted">
                                                        Lampiran:{" "}
                                                        {n.attachment_name}
                                                    </p>
                                                )}
                                            </div>

                                            <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onOpen(
                                                            n.task_id,
                                                            n.message_id,
                                                        )
                                                    }
                                                    className="inline-flex max-w-full items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                >
                                                    <MessageSquare className="h-3 w-3 shrink-0" />
                                                    <span className="truncate">
                                                        Buka chat:{" "}
                                                        {n.task_title}
                                                    </span>
                                                </button>
                                                {canUnpin && (
                                                    <button
                                                        type="button"
                                                        disabled={unpinningId === n.message_id}
                                                        onClick={() =>
                                                            router.patch(
                                                                `/tasks/${n.task_id}/messages/${n.message_id}/note`,
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                    preserveState: true,
                                                                    onStart: () => setUnpinningId(n.message_id),
                                                                    onFinish: () => setUnpinningId(null),
                                                                },
                                                            )
                                                        }
                                                        className="inline-flex min-h-[36px] items-center gap-1 rounded-lg px-2 py-1 text-[11px] font-semibold text-text-muted hover:bg-surface-muted hover:text-rose-600 disabled:opacity-50 sm:min-h-0"
                                                    >
                                                        <PinOff className="h-3 w-3" />
                                                        {unpinningId === n.message_id ? "Melepas..." : "Lepas dari Note"}
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </section>
            ))}
        </div>
    );
}
