import { router } from "@inertiajs/react";
import {
    CalendarRange,
    CheckCircle2,
    Clock3,
    Flag,
    RefreshCw,
    Sparkles,
    Users,
    X,
} from "lucide-react";
import { Fragment, useEffect, useState } from "react";

export type WeeklyRecapRow = {
    id: number;
    label: string;
    week_start: string;
    week_end: string;
    summary: string;
    engine: string;
    created_at: string | null;
    facts: {
        totals: {
            created: number;
            completed: number;
            open: number;
            overdue: number;
            revision: number;
            messages: number;
            proofs: number;
            orders: number;
            orders_shipped: number;
        };
        completed: { id: number; title: string; who: string }[];
        open: {
            id: number;
            title: string;
            who: string;
            status: string;
            since: string;
        }[];
        decisions: {
            task_id: number;
            task: string;
            text: string;
            by: string;
        }[];
        people: {
            name: string;
            role: string;
            completed: number;
            open: number;
            messages: number;
            proofs: number;
        }[];
    };
};

/** **tebal** sederhana untuk ringkasan AI. */
function Bold({ text }: { text: string }) {
    return (
        <>
            {text.split(/(\*\*[^*]+\*\*)/g).map((part, i) =>
                part.startsWith("**") && part.endsWith("**") ? (
                    <strong key={i} className="font-semibold text-text-primary">
                        {part.slice(2, -2)}
                    </strong>
                ) : (
                    <Fragment key={i}>{part}</Fragment>
                ),
            )}
        </>
    );
}

function shortDate(iso: string): string {
    return new Date(`${iso}T00:00:00`).toLocaleDateString("id-ID", {
        day: "numeric",
        month: "short",
    });
}

export function WeeklyRecapModal({
    recaps,
    initialId,
    canRegenerate,
    onClose,
    onOpenTask,
}: {
    recaps: WeeklyRecapRow[];
    initialId: number | null;
    canRegenerate: boolean;
    onClose: () => void;
    onOpenTask: (taskId: number) => void;
}) {
    const [currentId, setCurrentId] = useState<number | null>(
        recaps.find((r) => r.id === initialId)?.id ?? recaps[0]?.id ?? null,
    );
    const [busy, setBusy] = useState(false);
    const recap = recaps.find((r) => r.id === currentId) ?? recaps[0] ?? null;

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => e.key === "Escape" && onClose();
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [onClose]);

    const regenerate = () => {
        setBusy(true);
        router.post(
            "/tasks/weekly-recap/regenerate",
            {},
            {
                preserveScroll: true,
                onFinish: () => setBusy(false),
            },
        );
    };

    const t = recap?.facts.totals;

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-black/40 p-0 sm:items-center sm:p-4"
            onClick={onClose}
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-label="Ringkasan mingguan"
                onClick={(e) => e.stopPropagation()}
                className="flex max-h-[92dvh] w-full max-w-2xl flex-col overflow-hidden rounded-t-2xl bg-surface shadow-xl sm:rounded-2xl"
            >
                <div className="flex items-start justify-between gap-3 border-b border-border-subtle px-5 py-4">
                    <div className="min-w-0">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-text-primary">
                            <CalendarRange className="h-4 w-4 text-violet-600" />
                            Ringkasan Mingguan
                        </h2>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Dibuat otomatis setiap Senin pagi untuk minggu
                            sebelumnya dan disimpan permanen.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                {recap === null ? (
                    <div className="space-y-3 px-5 py-10 text-center text-sm text-text-muted">
                        <p>
                            Belum ada ringkasan. Ringkasan pertama akan muncul
                            Senin depan pukul 07.30 WIB.
                        </p>
                        {canRegenerate && (
                            <button
                                type="button"
                                onClick={regenerate}
                                disabled={busy}
                                className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <Sparkles className="h-4 w-4" />
                                {busy
                                    ? "Membuat..."
                                    : "Buat ringkasan minggu lalu"}
                            </button>
                        )}
                    </div>
                ) : (
                    <div className="min-h-0 flex-1 space-y-4 overflow-y-auto px-5 py-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                value={recap.id}
                                onChange={(e) =>
                                    setCurrentId(Number(e.target.value))
                                }
                                aria-label="Pilih minggu"
                                className="h-8 rounded-lg border border-border-subtle bg-surface px-2 text-[13px] font-medium text-text-primary outline-none focus:border-navy"
                            >
                                {recaps.map((r) => (
                                    <option key={r.id} value={r.id}>
                                        {r.label}
                                    </option>
                                ))}
                            </select>
                            <span className="rounded-md bg-violet-50 px-2 py-1 text-[11px] font-medium text-violet-700">
                                {recap.engine === "gemini"
                                    ? "Ditulis asisten AI"
                                    : "Ringkasan otomatis"}
                            </span>
                            {canRegenerate && recap.id === recaps[0]?.id && (
                                <button
                                    type="button"
                                    onClick={regenerate}
                                    disabled={busy}
                                    title="Hitung ulang ringkasan minggu lalu dengan data terbaru"
                                    className="ml-auto inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-xs text-text-muted hover:bg-surface-muted hover:text-text-primary disabled:opacity-60"
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${busy ? "animate-spin" : ""}`}
                                    />
                                    Perbarui
                                </button>
                            )}
                        </div>

                        <p className="rounded-xl border border-violet-100 bg-violet-50/50 p-3.5 text-[13px] leading-relaxed text-text-secondary">
                            <Bold text={recap.summary} />
                        </p>

                        {t && (
                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                {[
                                    ["NOT selesai", t.completed],
                                    ["Masih berjalan", t.open],
                                    ["Lewat jadwal", t.overdue],
                                    [
                                        "Pesan dan bukti",
                                        `${t.messages} · ${t.proofs}`,
                                    ],
                                ].map(([label, value]) => (
                                    <div
                                        key={label}
                                        className="rounded-lg border border-border-subtle px-3 py-2"
                                    >
                                        <p className="text-[11px] text-text-muted">
                                            {label}
                                        </p>
                                        <p className="text-lg font-semibold text-text-primary tabular-nums">
                                            {value}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        )}

                        <Section
                            icon={
                                <Flag className="h-3.5 w-3.5 text-violet-600" />
                            }
                            title="Keputusan penting"
                            empty="Tidak ada pesan yang ditandai keputusan."
                            items={recap.facts.decisions.map((d, i) => (
                                <button
                                    key={i}
                                    type="button"
                                    onClick={() => onOpenTask(d.task_id)}
                                    className="block w-full rounded-lg px-2 py-1.5 text-left hover:bg-surface-muted"
                                >
                                    <span className="block text-[13px] text-text-primary">
                                        {d.text}
                                    </span>
                                    <span className="text-[11px] text-text-muted">
                                        {d.by} · {d.task}
                                    </span>
                                </button>
                            ))}
                        />

                        <Section
                            icon={
                                <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" />
                            }
                            title="Selesai"
                            empty="Belum ada NOT yang selesai minggu itu."
                            items={recap.facts.completed.map((c) => (
                                <button
                                    key={c.id}
                                    type="button"
                                    onClick={() => onOpenTask(c.id)}
                                    className="flex w-full items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-left hover:bg-surface-muted"
                                >
                                    <span className="truncate text-[13px] text-text-primary">
                                        {c.title}
                                    </span>
                                    <span className="shrink-0 text-[11px] text-text-muted">
                                        {c.who}
                                    </span>
                                </button>
                            ))}
                        />

                        <Section
                            icon={
                                <Clock3 className="h-3.5 w-3.5 text-amber-600" />
                            }
                            title="Masih berjalan"
                            empty="Semua NOT sudah tuntas."
                            items={recap.facts.open.map((o) => (
                                <button
                                    key={o.id}
                                    type="button"
                                    onClick={() => onOpenTask(o.id)}
                                    className="flex w-full items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-left hover:bg-surface-muted"
                                >
                                    <span className="min-w-0">
                                        <span className="block truncate text-[13px] text-text-primary">
                                            {o.title}
                                        </span>
                                        <span className="text-[11px] text-text-muted">
                                            {o.who} · sejak {shortDate(o.since)}
                                        </span>
                                    </span>
                                    <span className="shrink-0 rounded-md bg-amber-50 px-1.5 py-0.5 text-[11px] whitespace-nowrap text-amber-700">
                                        {o.status}
                                    </span>
                                </button>
                            ))}
                        />

                        <Section
                            icon={
                                <Users className="h-3.5 w-3.5 text-sky-600" />
                            }
                            title="Per orang"
                            empty="Belum ada aktivitas per orang."
                            items={recap.facts.people.map((p) => (
                                <div
                                    key={p.name}
                                    className="flex items-center justify-between gap-2 px-2 py-1.5 text-[13px]"
                                >
                                    <span className="min-w-0 truncate text-text-primary">
                                        {p.name}{" "}
                                        <span className="text-[11px] text-text-muted">
                                            {p.role}
                                        </span>
                                    </span>
                                    <span className="shrink-0 text-[11px] text-text-muted tabular-nums">
                                        {p.completed} selesai · {p.open}{" "}
                                        berjalan · {p.messages} pesan ·{" "}
                                        {p.proofs} bukti
                                    </span>
                                </div>
                            ))}
                        />
                    </div>
                )}
            </div>
        </div>
    );
}

function Section({
    icon,
    title,
    empty,
    items,
}: {
    icon: React.ReactNode;
    title: string;
    empty: string;
    items: React.ReactNode[];
}) {
    return (
        <div>
            <h3 className="mb-1 flex items-center gap-1.5 text-xs font-semibold tracking-wide text-text-muted uppercase">
                {icon}
                {title}
                {items.length > 0 && (
                    <span className="font-normal tabular-nums">
                        ({items.length})
                    </span>
                )}
            </h3>
            {items.length > 0 ? (
                <div className="divide-y divide-border-subtle/60 rounded-xl border border-border-subtle">
                    {items}
                </div>
            ) : (
                <p className="px-2 text-[13px] text-text-muted">{empty}</p>
            )}
        </div>
    );
}
