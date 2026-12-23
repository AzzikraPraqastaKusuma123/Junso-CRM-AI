import { router } from "@inertiajs/react";
import {
    ArrowUpRight,
    CalendarRange,
    CheckCircle2,
    Clock3,
    Flag,
    Paperclip,
    RefreshCw,
    Sparkles,
    Users,
    X,
} from "lucide-react";
import { Fragment, useEffect, useState } from "react";
import { GroupRoomAvatar } from "@/components/not/group-room-avatar";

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
            assistant_reports?: number;
            technical_issues?: number;
        };
        assistant_room_id?: number | null;
        assistant_reports?: {
            id: number;
            task_id: number;
            kind: string;
            kind_label: string;
            title: string;
            excerpt: string;
            at_label: string;
        }[];
        technical_room_id?: number | null;
        technical_issues?: {
            id: number;
            task_id: number;
            sender: string;
            role: string;
            text: string;
            has_attachment: boolean;
            at_label: string;
        }[];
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
    onOpenTask: (taskId: number, messageId?: number | null) => void;
}) {
    const [currentId, setCurrentId] = useState<number | null>(
        recaps.find((r) => r.id === initialId)?.id ?? recaps[0]?.id ?? null,
    );
    const [busyScope, setBusyScope] = useState<"last" | "current" | null>(null);
    const recap = recaps.find((r) => r.id === currentId) ?? recaps[0] ?? null;

    useEffect(() => {
        if (initialId && recaps.some((r) => r.id === initialId)) {
            setCurrentId(initialId);
        }
    }, [initialId, recaps]);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => e.key === "Escape" && onClose();
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [onClose]);

    const regenerate = (scope: "last" | "current" = "last") => {
        setBusyScope(scope);
        router.post(
            "/tasks/weekly-recap/regenerate",
            { scope },
            {
                preserveScroll: true,
                onFinish: () => setBusyScope(null),
            },
        );
    };

    const t = recap?.facts.totals;
    const assistantReports = recap?.facts.assistant_reports ?? [];
    const technicalIssues = recap?.facts.technical_issues ?? [];

    return (
        <div
            className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/45 p-0 backdrop-blur-[1px] sm:items-center sm:p-4"
            onClick={onClose}
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-label="Laporan Mingguan NOT"
                onClick={(e) => e.stopPropagation()}
                className="flex max-h-[92dvh] w-full max-w-3xl flex-col overflow-hidden rounded-t-2xl border border-border-subtle bg-surface shadow-2xl sm:rounded-2xl"
            >
                <div className="flex items-start justify-between gap-3 border-b border-border-subtle px-5 py-4">
                    <div className="min-w-0">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-text-primary">
                            <CalendarRange className="h-4 w-4 text-navy" />
                            Laporan Mingguan
                        </h2>
                        <p className="mt-0.5 text-xs text-text-muted">
                            Mencakup tugas NOT, keputusan penting, laporan grup
                            Asisten Junso, dan catatan grup Masalah Teknis.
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
                            Belum ada laporan mingguan tersimpan. Laporan
                            otomatis dibuat setiap Senin pagi pukul 07.30 WIB.
                        </p>
                        {canRegenerate && (
                            <div className="flex flex-wrap items-center justify-center gap-2">
                                <button
                                    type="button"
                                    onClick={() => regenerate("current")}
                                    disabled={busyScope !== null}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-3.5 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <Sparkles className="h-4 w-4" />
                                    {busyScope === "current"
                                        ? "Membuat..."
                                        : "Buat laporan minggu ini"}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => regenerate("last")}
                                    disabled={busyScope !== null}
                                    className="inline-flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3.5 text-[13px] font-medium text-text-primary hover:bg-surface-muted disabled:opacity-60"
                                >
                                    {busyScope === "last"
                                        ? "Membuat..."
                                        : "Buat laporan minggu lalu"}
                                </button>
                            </div>
                        )}
                    </div>
                ) : (
                    <div className="min-h-0 flex-1 space-y-5 overflow-y-auto px-5 py-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                value={recap.id}
                                onChange={(e) =>
                                    setCurrentId(Number(e.target.value))
                                }
                                aria-label="Pilih minggu"
                                className="h-8.5 rounded-xl border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary outline-none focus:border-navy"
                            >
                                {recaps.map((r) => (
                                    <option key={r.id} value={r.id}>
                                        {r.label}
                                    </option>
                                ))}
                            </select>
                            <span className="rounded-full border border-navy/15 bg-indigo-50 px-2.5 py-0.5 text-[11px] font-medium text-navy">
                                {recap.engine === "gemini"
                                    ? "Ringkasan Asisten Junso"
                                    : "Ringkasan Otomatis"}
                            </span>
                            {canRegenerate && (
                                <div className="ml-auto flex flex-wrap items-center gap-1.5">
                                    <button
                                        type="button"
                                        onClick={() => regenerate("current")}
                                        disabled={busyScope !== null}
                                        title="Hitung ulang laporan untuk minggu berjalan saat ini"
                                        className="inline-flex h-8 items-center gap-1.5 rounded-xl bg-navy px-2.5 text-xs font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                                    >
                                        <RefreshCw
                                            className={`h-3.5 w-3.5 ${busyScope === "current" ? "animate-spin" : ""}`}
                                        />
                                        Minggu Ini
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => regenerate("last")}
                                        disabled={busyScope !== null}
                                        title="Hitung ulang laporan minggu lalu dengan data terbaru"
                                        className="inline-flex h-8 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-2.5 text-xs font-medium text-text-secondary hover:bg-surface-muted hover:text-text-primary disabled:opacity-60"
                                    >
                                        <RefreshCw
                                            className={`h-3.5 w-3.5 ${busyScope === "last" ? "animate-spin" : ""}`}
                                        />
                                        Minggu Lalu
                                    </button>
                                </div>
                            )}
                        </div>

                        <p className="rounded-xl border border-navy/15 bg-indigo-50/45 p-3.5 text-[13px] leading-relaxed text-text-secondary">
                            <Bold text={recap.summary} />
                        </p>

                        {t && (
                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
                                {[
                                    ["NOT selesai", t.completed],
                                    ["Masih berjalan", t.open],
                                    ["Lewat jadwal", t.overdue],
                                    [
                                        "Pesan · Bukti",
                                        `${t.messages} · ${t.proofs}`,
                                    ],
                                    [
                                        "Laporan Asisten Junso",
                                        t.assistant_reports ??
                                            assistantReports.length,
                                    ],
                                    [
                                        "Masalah Teknis",
                                        t.technical_issues ??
                                            technicalIssues.length,
                                    ],
                                ].map(([label, value]) => (
                                    <div
                                        key={label}
                                        className="rounded-xl border border-border-subtle bg-surface-muted/35 px-3 py-2.5"
                                    >
                                        <p className="truncate text-[11px] text-text-muted">
                                            {label}
                                        </p>
                                        <p className="mt-0.5 text-base font-semibold text-text-primary tabular-nums">
                                            {value}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        )}

                        {/* 2 Bagian Baru: Laporan Grup Asisten AI & Masalah Teknis */}
                        <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                            <Section
                                icon={
                                    <GroupRoomAvatar
                                        type="daily_assistant"
                                        size={18}
                                    />
                                }
                                title="Laporan Grup Asisten Junso"
                                empty="Belum ada laporan Asisten Junso pada minggu ini."
                                headerAction={
                                    recap.facts.assistant_room_id ? (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onOpenTask(
                                                    recap.facts
                                                        .assistant_room_id!,
                                                )
                                            }
                                            className="inline-flex items-center gap-0.5 text-[11px] font-semibold text-navy hover:underline"
                                        >
                                            Buka grup
                                            <ArrowUpRight className="h-3 w-3" />
                                        </button>
                                    ) : undefined
                                }
                                items={assistantReports.map((rep) => (
                                    <button
                                        key={rep.id}
                                        type="button"
                                        onClick={() =>
                                            onOpenTask(rep.task_id, rep.id)
                                        }
                                        className="block w-full px-3 py-2.5 text-left transition-colors hover:bg-surface-muted/60"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="rounded bg-indigo-50 px-1.5 py-px text-[10px] font-semibold text-navy">
                                                {rep.kind_label}
                                            </span>
                                            <span className="text-[10.5px] text-text-muted tabular-nums">
                                                {rep.at_label}
                                            </span>
                                        </div>
                                        <span className="mt-1 block line-clamp-1 text-[12.5px] font-semibold text-text-primary">
                                            {rep.title}
                                        </span>
                                        <span className="mt-0.5 block line-clamp-2 text-[11.5px] text-text-muted">
                                            {rep.excerpt}
                                        </span>
                                    </button>
                                ))}
                            />

                            <Section
                                icon={
                                    <GroupRoomAvatar
                                        type="tech_support"
                                        size={18}
                                    />
                                }
                                title="Laporan Grup Masalah Teknis"
                                empty="Tidak ada laporan masalah teknis pada minggu ini."
                                headerAction={
                                    recap.facts.technical_room_id ? (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                onOpenTask(
                                                    recap.facts
                                                        .technical_room_id!,
                                                )
                                            }
                                            className="inline-flex items-center gap-0.5 text-[11px] font-semibold text-navy hover:underline"
                                        >
                                            Buka grup
                                            <ArrowUpRight className="h-3 w-3" />
                                        </button>
                                    ) : undefined
                                }
                                items={technicalIssues.map((iss) => (
                                    <button
                                        key={iss.id}
                                        type="button"
                                        onClick={() =>
                                            onOpenTask(iss.task_id, iss.id)
                                        }
                                        className="block w-full px-3 py-2.5 text-left transition-colors hover:bg-surface-muted/60"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span className="truncate text-[12px] font-semibold text-text-primary">
                                                {iss.sender}{" "}
                                                <span className="font-normal text-text-muted">
                                                    · {iss.role}
                                                </span>
                                            </span>
                                            <span className="shrink-0 text-[10.5px] text-text-muted tabular-nums">
                                                {iss.at_label}
                                            </span>
                                        </div>
                                        <span className="mt-1 block line-clamp-2 text-[12px] text-text-secondary">
                                            {iss.text}
                                        </span>
                                        {iss.has_attachment && (
                                            <span className="mt-1 inline-flex items-center gap-1 text-[10.5px] text-text-muted">
                                                <Paperclip className="h-2.5 w-2.5" />
                                                Lampiran tersedia
                                            </span>
                                        )}
                                    </button>
                                ))}
                            />
                        </div>

                        <Section
                            icon={<Flag className="h-3.5 w-3.5 text-navy" />}
                            title="Keputusan penting"
                            empty="Tidak ada pesan yang ditandai keputusan."
                            items={recap.facts.decisions.map((d, i) => (
                                <button
                                    key={i}
                                    type="button"
                                    onClick={() => onOpenTask(d.task_id)}
                                    className="block w-full px-3 py-2 text-left hover:bg-surface-muted/60"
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
                                    className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left hover:bg-surface-muted/60"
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
                                    className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left hover:bg-surface-muted/60"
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
                            icon={<Users className="h-3.5 w-3.5 text-navy" />}
                            title="Aktivitas per orang"
                            empty="Belum ada aktivitas per orang."
                            items={recap.facts.people.map((p) => (
                                <div
                                    key={p.name}
                                    className="flex items-center justify-between gap-2 px-3 py-2 text-[13px]"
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
    headerAction,
}: {
    icon: React.ReactNode;
    title: string;
    empty: string;
    items: React.ReactNode[];
    headerAction?: React.ReactNode;
}) {
    return (
        <div>
            <div className="mb-1.5 flex items-center justify-between gap-2">
                <h3 className="flex items-center gap-1.5 text-xs font-semibold tracking-wide text-text-muted uppercase">
                    {icon}
                    {title}
                    {items.length > 0 && (
                        <span className="font-normal tabular-nums">
                            ({items.length})
                        </span>
                    )}
                </h3>
                {headerAction}
            </div>
            {items.length > 0 ? (
                <div className="max-h-60 divide-y divide-border-subtle/60 overflow-y-auto rounded-xl border border-border-subtle bg-surface">
                    {items}
                </div>
            ) : (
                <p className="rounded-xl border border-dashed border-border-subtle px-3 py-4 text-center text-xs text-text-muted">
                    {empty}
                </p>
            )}
        </div>
    );
}
