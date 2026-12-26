import {
    Download,
    ExternalLink,
    FileText,
    Film,
    Image as ImageIcon,
} from "lucide-react";
import { useState } from "react";
import { formatBytes } from "@/components/not/file-rules";
import type { TaskPriorityCode, TaskStatusCode } from "@/types";

export type TaskMessageRow = {
    id: number;
    user_id: number;
    is_bot?: boolean;
    sender_name: string;
    sender_role: string;
    sender_role_label: string;
    sender_avatar_url?: string | null;
    sender_avatar_preset?: string | null;
    is_mine: boolean;
    can_delete?: boolean;
    can_reply_private?: boolean;
    message: string;
    /** Asal pesan yang diteruskan, contoh "Budi, dari NOT Promo 12.12". */
    forwarded_from?: string | null;
    reply_to?: {
        id: number;
        sender_name: string;
        excerpt: string;
        has_attachment?: boolean;
    } | null;
    message_type: string;
    routed_task_id?: number | null;
    routed_scope?: string | null;
    routed_category?: string | null;
    routed_category_label?: string | null;
    attachment_url: string | null;
    attachment_name: string | null;
    attachment_mime: string | null;
    attachment_size: number | null;
    attachment_is_image: boolean;
    attachment_is_video?: boolean;
    is_proof: boolean;
    is_daily_note: boolean;
    is_decision?: boolean;
    decision_marked_by?: string | null;
    decision_marked_at?: string | null;
    created_at: string | null;
    created_full_label?: string | null;
};

export type TaskRow = {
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
    start_date: string;
    end_date: string;
    is_overdue: boolean;
    can_schedule: boolean;
    start_time?: string | null;
    due_time: string | null;
    is_pinned_note: boolean;
    source_path: string | null;
    source_label: string | null;
    is_assistant_room?: boolean;
    is_notification_only?: boolean;
    room_avatar_type?:
        | "all_team"
        | "daily_assistant"
        | "tech_support"
        | "content_live"
        | "content_video"
        | "custom_group"
        | null;
    creator_name: string;
    creator_role_label: string;
    creator_avatar_url?: string | null;
    creator_avatar_preset?: string | null;
    assigned_to: number | null;
    assignee_name: string;
    assignee_avatar_url?: string | null;
    assignee_avatar_preset?: string | null;
    /** Jenis ruang chat: system (Semua Orang), direct (1-ke-1), group (Admin), atau task (NOT). */
    room_kind?: "system" | "direct" | "group" | "task";
    is_group?: boolean;
    member_count?: number | null;
    peer_id?: number | null;
    peer_name?: string | null;
    peer_role_label?: string | null;
    peer_avatar_url?: string | null;
    peer_avatar_preset?: string | null;
    /** NOT pribadi hanya terlihat oleh pembuat dan penerima yang dicentang. */
    is_private?: boolean;
    /** 1 ruang permanen "Semua Orang" (Admin, Owner, Karyawan), terkunci anti-hapus. */
    is_system_room?: boolean;
    /** NOT rutin harian: tampil di tab Harian & Hari Ini setiap hari. */
    is_daily_routine?: boolean;
    recipients?: Array<{
        id: number;
        name: string;
        avatar_url?: string | null;
        avatar_preset?: string | null;
    }>;
    /** Disembunyikan dari daftar orang ini saja. */
    is_hidden?: boolean;
    can_hide?: boolean;
    /** Boleh dihapus: Owner atau pembuat NOT (false untuk ruang permanen). */
    can_delete?: boolean;
    submitted_at: string | null;
    completed_at: string | null;
    created_at: string | null;
    attachments_count: number;
    proof_count: number;
    decisions_count?: number;
    unread_count: number;
    /** Boleh mengubah status / menandai keputusan (Owner, pembuat, penerima, atau NOT tim). */
    can_act: boolean;
    /** Semua pengguna di ruang ini bebas chat / balas / kirim lampiran. */
    can_chat?: boolean;
    messages: TaskMessageRow[];
};

export function formatClock(iso: string | null): string {
    if (!iso) {
        return "";
    }
    try {
        return new Date(iso)
            .toLocaleTimeString("id-ID", {
                hour: "2-digit",
                minute: "2-digit",
                timeZone: "Asia/Jakarta",
            })
            .replace(".", ":");
    } catch {
        return "";
    }
}

export function getWibDateKey(iso: string | null): string {
    if (!iso) {
        return "";
    }
    try {
        return new Intl.DateTimeFormat("en-CA", {
            timeZone: "Asia/Jakarta",
            year: "numeric",
            month: "2-digit",
            day: "2-digit",
        }).format(new Date(iso));
    } catch {
        return "";
    }
}

export function formatFullDateTimeWib(iso: string | null): string {
    if (!iso) {
        return "";
    }
    try {
        const d = new Date(iso);
        const datePart = d.toLocaleDateString("id-ID", {
            weekday: "long",
            day: "numeric",
            month: "short",
            year: "numeric",
            timeZone: "Asia/Jakarta",
        });
        const timePart = d
            .toLocaleTimeString("id-ID", {
                hour: "2-digit",
                minute: "2-digit",
                second: "2-digit",
                timeZone: "Asia/Jakarta",
            })
            .replace(/\./g, ":");
        return `${datePart} · ${timePart} WIB`;
    } catch {
        return "";
    }
}

export function formatChatDateDivider(
    dateKey: string,
    todayDate?: string,
): string {
    if (!dateKey) {
        return "";
    }
    try {
        const longDate = new Date(`${dateKey}T12:00:00Z`).toLocaleDateString(
            "id-ID",
            {
                weekday: "long",
                day: "numeric",
                month: "short",
                year: "numeric",
                timeZone: "UTC",
            },
        );
        if (todayDate) {
            if (dateKey === todayDate) {
                return `Hari Ini · ${longDate}`;
            }
            const t = new Date(`${todayDate}T00:00:00Z`);
            t.setUTCDate(t.getUTCDate() - 1);
            if (dateKey === t.toISOString().slice(0, 10)) {
                return `Kemarin · ${longDate}`;
            }
        }
        return longDate;
    } catch {
        return dateKey;
    }
}

export function formatSidebarDateTime(
    iso: string | null,
    todayDate: string,
    fallbackDate?: string,
): string {
    const key = getWibDateKey(iso) || fallbackDate || "";
    const clock = formatClock(iso);
    if (!key) return clock ? `${clock} WIB` : "";
    if (key === todayDate) {
        return clock ? `${clock} WIB` : "Hari ini";
    }
    try {
        const t = new Date(`${todayDate}T00:00:00Z`);
        t.setUTCDate(t.getUTCDate() - 1);
        if (key === t.toISOString().slice(0, 10)) {
            return clock ? `Kemarin · ${clock}` : "Kemarin";
        }
        const short = new Date(`${key}T12:00:00Z`).toLocaleDateString("id-ID", {
            day: "numeric",
            month: "short",
            timeZone: "UTC",
        });
        return clock ? `${short} · ${clock}` : short;
    } catch {
        return fallbackDate ? fallbackDate.slice(5) : "";
    }
}

export function AttachmentBlock({
    msg,
    mine,
    onZoom,
}: {
    msg: TaskMessageRow;
    mine: boolean;
    onZoom: (url: string, name: string) => void;
}) {
    const [imgBroken, setImgBroken] = useState(false);

    if (!msg.attachment_url) {
        return null;
    }

    const displayName = msg.attachment_name || "Lampiran";

    if (msg.attachment_is_image) {
        if (imgBroken) {
            return (
                <div
                    className={`flex items-center gap-2 rounded-xl border px-3 py-2 text-xs ${
                        mine
                            ? "border-white/20 bg-white/10 text-white"
                            : "border-border-subtle bg-surface-muted/70 text-text-primary"
                    }`}
                >
                    <ImageIcon className="h-4 w-4 shrink-0 opacity-75" />
                    <span className="truncate font-medium">{displayName}</span>
                </div>
            );
        }

        return (
            <button
                type="button"
                onClick={() => onZoom(msg.attachment_url!, displayName)}
                className="group relative block min-h-[48px] max-w-full overflow-hidden rounded-xl border border-black/10 bg-surface-muted/60"
            >
                <img
                    src={msg.attachment_url}
                    alt={displayName}
                    onError={() => setImgBroken(true)}
                    className="max-h-56 w-full max-w-[220px] object-cover transition-transform group-hover:scale-[1.02] sm:max-w-[260px]"
                />
                <span className="absolute right-2 bottom-2 rounded bg-slate-950/65 px-2 py-0.5 text-[11px] font-semibold text-white">
                    Perbesar
                </span>
            </button>
        );
    }

    if (msg.attachment_is_video) {
        return (
            <div className="w-full max-w-[min(300px,100%)] overflow-hidden space-y-1">
                <video
                    src={msg.attachment_url}
                    controls
                    playsInline
                    preload="metadata"
                    className="max-h-80 w-full rounded-xl border border-black/10 bg-black"
                >
                    Browser ini tidak bisa memutar video ini.
                </video>
                <div
                    className={`flex items-center justify-between gap-2 text-[11px] ${
                        mine ? "text-white/80" : "text-text-muted"
                    }`}
                >
                    <span className="flex min-w-0 items-center gap-1">
                        <Film className="h-3 w-3 shrink-0" />
                        <span className="truncate">{displayName}</span>
                        {msg.attachment_size ? (
                            <span className="shrink-0">
                                {formatBytes(msg.attachment_size)}
                            </span>
                        ) : null}
                    </span>
                    <a
                        href={`${msg.attachment_url}?download=1`}
                        className="inline-flex shrink-0 items-center gap-1 font-semibold hover:underline"
                    >
                        <Download className="h-3 w-3" />
                        Unduh
                    </a>
                </div>
            </div>
        );
    }

    const isPdf = msg.attachment_mime === "application/pdf";

    return (
        <div
            className={`flex max-w-full items-center justify-between gap-2.5 overflow-hidden rounded-xl border p-2.5 text-xs ${
                mine
                    ? "border-white/20 bg-white/10 text-white"
                    : "border-border-subtle bg-surface-muted/70 text-text-primary"
            }`}
        >
            <div className="flex min-w-0 items-center gap-2">
                <span
                    className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg ${
                        mine ? "bg-white/15 text-white" : "bg-white text-navy"
                    }`}
                >
                    <FileText className="h-4 w-4" />
                </span>
                <div className="min-w-0">
                    <p className="truncate font-semibold">{displayName}</p>
                    {msg.attachment_size ? (
                        <p
                            className={`text-[11px] ${
                                mine ? "text-white/75" : "text-text-muted"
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
                            mine ? "hover:bg-white/20" : "hover:bg-surface"
                        }`}
                    >
                        <ExternalLink className="h-3.5 w-3.5" />
                    </a>
                )}
                <a
                    href={`${msg.attachment_url}?download=1`}
                    aria-label="Unduh file"
                    className={`rounded-lg p-1.5 ${
                        mine ? "hover:bg-white/20" : "hover:bg-surface"
                    }`}
                >
                    <Download className="h-3.5 w-3.5" />
                </a>
            </div>
        </div>
    );
}
