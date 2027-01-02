import {
    Flag,
    Forward,
    Lock,
    MoreVertical,
    Plus,
    Reply,
    StickyNote,
    Trash2,
} from "lucide-react";
import type { TaskMessageRow } from "@/components/not/attachment-block";

export function MessageActionMenu({
    msg,
    isOpen,
    onToggleOpen,
    onClose,
    openUpward = false,
    showReply = true,
    showPromote = true,
    showReplyPrivate = false,
    showForward = true,
    showToggleNote = false,
    showToggleDecision = false,
    showDelete = false,
    confirmDelete = false,
    onReply,
    onPromote,
    onReplyPrivate,
    onForward,
    onToggleNote,
    onToggleDecision,
    onRequestDelete,
    onConfirmDelete,
    onCancelDelete,
}: {
    msg: TaskMessageRow;
    isOpen: boolean;
    onToggleOpen: () => void;
    onClose: () => void;
    openUpward?: boolean;
    showReply?: boolean;
    showPromote?: boolean;
    showReplyPrivate?: boolean;
    showForward?: boolean;
    showToggleNote?: boolean;
    showToggleDecision?: boolean;
    showDelete?: boolean;
    confirmDelete?: boolean;
    onReply?: () => void;
    onPromote?: () => void;
    onReplyPrivate?: () => void;
    onForward?: () => void;
    onToggleNote?: () => void;
    onToggleDecision?: () => void;
    onRequestDelete?: () => void;
    onConfirmDelete?: () => void;
    onCancelDelete?: () => void;
}) {
    const hasAny =
        showReply ||
        showPromote ||
        showReplyPrivate ||
        showForward ||
        showToggleNote ||
        showToggleDecision ||
        showDelete;

    if (!hasAny || msg.id <= 0) {
        return null;
    }

    return (
        <div
            className="relative shrink-0 self-center"
            onClick={(e) => e.stopPropagation()}
        >
            <button
                type="button"
                data-compact="1"
                onClick={onToggleOpen}
                aria-label="Aksi pesan"
                aria-expanded={isOpen}
                title="Aksi pesan"
                className={`inline-flex h-9 w-9 items-center justify-center rounded-full text-text-muted transition-all duration-150 hover:bg-black/5 hover:text-text-primary sm:h-7 sm:w-7 ${
                    isOpen
                        ? "bg-black/5 text-text-primary opacity-100"
                        : "opacity-80 [@media(hover:hover)]:opacity-0 [@media(hover:hover)]:group-hover:opacity-100 focus:opacity-100"
                }`}
            >
                <MoreVertical className="h-4 w-4 sm:h-3.5 sm:w-3.5" />
            </button>

            {isOpen && (
                <div
                    role="menu"
                    className={`absolute z-30 w-44 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-border-subtle bg-surface py-1 text-xs text-text-primary shadow-lg ${
                        openUpward ? "bottom-full mb-1" : "top-full mt-1"
                    } ${msg.is_mine ? "right-0" : "left-0"}`}
                >
                    {showReply && onReply && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                onClose();
                                onReply();
                            }}
                            className="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-surface-muted"
                        >
                            <Reply className="h-3.5 w-3.5 text-text-muted" />
                            <span>Balas</span>
                        </button>
                    )}

                    {showPromote && !msg.routed_task_id && onPromote && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                onClose();
                                onPromote();
                            }}
                            className="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-surface-muted"
                        >
                            <Plus className="h-3.5 w-3.5 text-navy" />
                            <span>Jadikan NOT</span>
                        </button>
                    )}

                    {showReplyPrivate && onReplyPrivate && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                onClose();
                                onReplyPrivate();
                            }}
                            className="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-surface-muted"
                        >
                            <Lock className="h-3.5 w-3.5 text-violet-700" />
                            <span>Chat 1-ke-1</span>
                        </button>
                    )}

                    {showForward && onForward && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                onClose();
                                onForward();
                            }}
                            className="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-surface-muted"
                        >
                            <Forward className="h-3.5 w-3.5 text-text-muted" />
                            <span>Teruskan</span>
                        </button>
                    )}

                    {showToggleNote && onToggleNote && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                onClose();
                                onToggleNote();
                            }}
                            className="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-surface-muted"
                        >
                            <StickyNote
                                className={`h-3.5 w-3.5 ${msg.is_daily_note ? "fill-amber-400 text-amber-600" : "text-text-muted"}`}
                            />
                            <span>
                                {msg.is_daily_note
                                    ? "Lepas dari Note"
                                    : "Simpan ke Note"}
                            </span>
                        </button>
                    )}

                    {showToggleDecision && onToggleDecision && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                onClose();
                                onToggleDecision();
                            }}
                            className="flex w-full items-center gap-2 px-3 py-1.5 text-left hover:bg-surface-muted"
                        >
                            <Flag
                                className={`h-3.5 w-3.5 ${msg.is_decision ? "fill-violet-500 text-violet-700" : "text-text-muted"}`}
                            />
                            <span>
                                {msg.is_decision
                                    ? "Batal Keputusan"
                                    : "Tandai Keputusan"}
                            </span>
                        </button>
                    )}

                    {showDelete &&
                        (confirmDelete ? (
                            <div className="mt-0.5 flex items-center justify-between gap-1 border-t border-border-subtle bg-rose-50 px-3 py-1.5 text-[11px] font-semibold text-rose-800">
                                <span>Hapus?</span>
                                <div className="flex items-center gap-2">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            onClose();
                                            onConfirmDelete?.();
                                        }}
                                        className="rounded bg-rose-600 px-1.5 py-0.5 text-white hover:bg-rose-700"
                                    >
                                        Ya
                                    </button>
                                    <button
                                        type="button"
                                        onClick={onCancelDelete}
                                        className="text-text-muted hover:text-text-primary"
                                    >
                                        Batal
                                    </button>
                                </div>
                            </div>
                        ) : (
                            <button
                                type="button"
                                role="menuitem"
                                onClick={onRequestDelete}
                                className="mt-0.5 flex w-full items-center gap-2 border-t border-border-subtle px-3 py-1.5 text-left text-rose-700 hover:bg-rose-50"
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                                <span>Hapus Pesan</span>
                            </button>
                        ))}
                </div>
            )}
        </div>
    );
}
