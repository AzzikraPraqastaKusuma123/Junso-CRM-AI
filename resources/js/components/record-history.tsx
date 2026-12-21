import { History, Loader2, X } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { formatDateTime } from "@/lib/format";
import type { RecordHistoryEvent, RecordHistoryItem } from "@/types";

export const RECORD_EVENT_BADGE: Record<
    RecordHistoryEvent,
    { label: string; className: string }
> = {
    created: {
        label: "Dibuat",
        className: "border-emerald-200 bg-emerald-50 text-emerald-700",
    },
    updated: {
        label: "Diubah",
        className: "border-amber-200 bg-amber-50 text-amber-700",
    },
    deleted: {
        label: "Dihapus",
        className: "border-rose-200 bg-rose-50 text-rose-700",
    },
};

/** Satu entri riwayat: siapa, kapan, dan kolom apa yang berubah. */
export function RecordHistoryEntry({
    item,
    showLabel = false,
}: {
    item: RecordHistoryItem;
    showLabel?: boolean;
}) {
    const badge = RECORD_EVENT_BADGE[item.event];

    return (
        <div className="py-2.5">
            <div className="flex items-start gap-2.5">
                <span
                    className={`mt-0.5 shrink-0 rounded-md border px-2 py-0.5 text-[10px] font-semibold ${badge.className}`}
                >
                    {badge.label}
                </span>
                <div className="min-w-0 flex-1">
                    <p className="text-[13px] text-text-primary">
                        <span className="font-semibold">{item.actor}</span>
                        {showLabel && (
                            <>
                                {" · "}
                                <span className="text-text-muted">
                                    {item.type_label}
                                </span>{" "}
                                {item.label}
                            </>
                        )}
                    </p>
                    {item.fields.length > 0 && (
                        <ul className="mt-1 space-y-0.5 text-[11.5px] text-text-muted">
                            {item.fields.map((f, idx) => (
                                <li key={idx} className="break-words">
                                    <span className="font-medium text-text-secondary">
                                        {f.field}
                                    </span>
                                    {": "}
                                    {item.event === "updated" ? (
                                        <>
                                            <span className="line-through decoration-rose-300">
                                                {f.old}
                                            </span>
                                            {" → "}
                                            <span className="text-text-primary">
                                                {f.new}
                                            </span>
                                        </>
                                    ) : (
                                        <span>{f.new ?? f.old}</span>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
                <span className="shrink-0 text-[11px] tabular-nums text-text-muted">
                    {formatDateTime(item.created_at)}
                </span>
            </div>
        </div>
    );
}

/** Tombol kecil di baris tabel untuk melihat riwayat satu data. */
export function RecordHistoryButton({
    type,
    id,
    label = "Riwayat",
}: {
    type: string;
    id: number;
    label?: string;
}) {
    const [open, setOpen] = useState(false);
    const [items, setItems] = useState<RecordHistoryItem[] | null>(null);
    const [failed, setFailed] = useState(false);
    const boxRef = useRef<HTMLDivElement | null>(null);

    useEffect(() => {
        if (!open) return;
        let cancelled = false;
        setItems(null);
        setFailed(false);
        fetch(`/riwayat-data/${type}/${id}`, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
        })
            .then((res) => (res.ok ? res.json() : Promise.reject()))
            .then((data: { items: RecordHistoryItem[] }) => {
                if (!cancelled) setItems(data.items);
            })
            .catch(() => {
                if (!cancelled) setFailed(true);
            });
        return () => {
            cancelled = true;
        };
    }, [open, type, id]);

    useEffect(() => {
        if (!open) return;
        const onDown = (e: MouseEvent) => {
            if (boxRef.current && !boxRef.current.contains(e.target as Node)) {
                setOpen(false);
            }
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") setOpen(false);
        };
        document.addEventListener("mousedown", onDown);
        document.addEventListener("keydown", onKey);
        return () => {
            document.removeEventListener("mousedown", onDown);
            document.removeEventListener("keydown", onKey);
        };
    }, [open]);

    return (
        <div ref={boxRef} className="relative inline-block">
            <button
                type="button"
                onClick={(e) => {
                    e.stopPropagation();
                    setOpen((v) => !v);
                }}
                title="Lihat siapa yang membuat, mengubah, dan menghapus"
                className="inline-flex h-7 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2 text-[11px] font-medium text-text-muted transition-colors hover:bg-surface-muted hover:text-text-primary"
            >
                <History className="h-3.5 w-3.5" />
                {label}
            </button>

            {open && (
                <div
                    onClick={(e) => e.stopPropagation()}
                    className="absolute right-0 z-40 mt-1 w-[min(92vw,380px)] rounded-xl border border-border-subtle bg-surface p-3 text-left shadow-lg"
                >
                    <div className="mb-1 flex items-center justify-between">
                        <p className="text-xs font-semibold text-text-primary">
                            Riwayat data
                        </p>
                        <button
                            type="button"
                            onClick={() => setOpen(false)}
                            className="rounded p-0.5 text-text-muted hover:bg-surface-muted"
                            aria-label="Tutup"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    </div>
                    <div className="max-h-72 overflow-y-auto">
                        {failed ? (
                            <p className="py-4 text-center text-[11px] text-text-muted">
                                Riwayat gagal dimuat.
                            </p>
                        ) : items === null ? (
                            <p className="flex items-center justify-center gap-1.5 py-4 text-[11px] text-text-muted">
                                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                                Memuat
                            </p>
                        ) : items.length === 0 ? (
                            <p className="py-4 text-center text-[11px] text-text-muted">
                                Belum ada perubahan tercatat.
                            </p>
                        ) : (
                            <div className="divide-y divide-border-subtle">
                                {items.map((item) => (
                                    <RecordHistoryEntry key={item.id} item={item} />
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
