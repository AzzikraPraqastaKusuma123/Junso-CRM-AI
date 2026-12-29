import { Head, Link, router, usePage } from "@inertiajs/react";
import { History, RotateCcw, Search } from "lucide-react";
import { useState } from "react";
import { RecordHistoryEntry } from "@/components/record-history";
import { PageHeader } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import type {
    ActivityLogActor,
    ActivityLogItem,
    ActivityLogKind,
    Paginated,
    PaginatorLink,
    RecordHistoryItem,
    SharedProps,
} from "@/types";

type LogTab = "aktivitas" | "data";

type ActivityLogFilters = {
    q: string;
    module: string;
    actor_id: string;
    kind: string;
    type: string;
    event: string;
    from: string;
    to: string;
};

type ActivityLogPageProps = SharedProps & {
    tab: LogTab;
    events: Paginated<ActivityLogItem> | null;
    records: Paginated<RecordHistoryItem> | null;
    recordTypes: Array<{ value: string; label: string }>;
    modules: string[];
    actors: ActivityLogActor[];
    filters: ActivityLogFilters;
};

const KIND_BADGE: Record<ActivityLogKind, { label: string; className: string }> =
    {
        baru: {
            label: "Baru",
            className: "border-emerald-200 bg-emerald-50 text-emerald-700",
        },
        edit: {
            label: "Edit",
            className: "border-amber-200 bg-amber-50 text-amber-700",
        },
        hapus: {
            label: "Hapus",
            className: "border-rose-200 bg-rose-50 text-rose-700",
        },
        lain: {
            label: "Aktivitas",
            className: "border-border-subtle bg-surface-muted text-text-muted",
        },
    };

const selectClass =
    "h-11 w-full min-w-0 rounded-lg border border-border-subtle bg-surface px-3 text-base text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-9 sm:w-auto sm:text-[13px]";

const cardClass =
    "min-w-0 rounded-[10px] border border-border-subtle bg-surface p-4 sm:p-5 lg:p-6";

const EMPTY_FILTERS: ActivityLogFilters = {
    q: "",
    module: "",
    actor_id: "",
    kind: "",
    type: "",
    event: "",
    from: "",
    to: "",
};

export default function ActivityLogPage() {
    const { tab, events, records, recordTypes, modules, actors, filters } =
        usePage<ActivityLogPageProps>().props;
    const [term, setTerm] = useState(filters.q);

    const go = (params: Record<string, string>) => {
        const clean = Object.fromEntries(
            Object.entries(params).filter(([, v]) => v !== ""),
        );
        router.get("/riwayat-aktivitas", clean, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const navigate = (next: Partial<ActivityLogFilters>) =>
        go({
            ...filters,
            ...next,
            tab: tab === "data" ? "data" : "",
        });

    const switchTab = (next: LogTab) => {
        setTerm("");
        go({ tab: next === "data" ? "data" : "" });
    };

    const reset = () => {
        setTerm("");
        go({ tab: tab === "data" ? "data" : "" });
    };

    const hasFilter = (
        Object.keys(EMPTY_FILTERS) as Array<keyof ActivityLogFilters>
    ).some((k) => filters[k] !== "");

    const page = tab === "data" ? records : events;

    return (
        <>
            <Head title="Riwayat Aktivitas" />

            <div className="space-y-4 sm:space-y-6">
                <PageHeader
                    title="Riwayat Aktivitas"
                    description="Siapa menambah, mengedit, dan menghapus data."
                />

                <div className="inline-flex rounded-xl border border-border-subtle bg-surface p-1">
                    {(
                        [
                            ["aktivitas", "Aktivitas"],
                            ["data", "Riwayat Data"],
                        ] as Array<[LogTab, string]>
                    ).map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => switchTab(key)}
                            aria-pressed={tab === key}
                            className={`rounded-lg px-3.5 py-1.5 text-xs font-semibold transition-colors ${
                                tab === key
                                    ? "bg-navy text-white"
                                    : "text-text-muted hover:text-text-primary"
                            }`}
                        >
                            {label}
                        </button>
                    ))}
                </div>

                <section className={cardClass}>
                    <div className="grid grid-cols-1 gap-2 min-[380px]:grid-cols-2 sm:flex sm:flex-wrap sm:items-center">
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                navigate({ q: term });
                            }}
                            className="relative col-span-full min-w-0 sm:min-w-[180px] sm:flex-1"
                        >
                            <Search className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-text-muted" />
                            <input
                                value={term}
                                onChange={(e) => setTerm(e.target.value)}
                                placeholder={
                                    tab === "data"
                                        ? "Cari nama data atau nama orang"
                                        : "Cari nama orang, modul, atau uraian"
                                }
                                className="h-11 w-full rounded-lg border border-border-subtle bg-surface pr-3 pl-8 text-base text-text-primary outline-none focus:border-navy sm:h-9 sm:text-[13px]"
                            />
                        </form>

                        {tab === "data" ? (
                            <>
                                <select
                                    aria-label="Filter perubahan"
                                    value={filters.event}
                                    onChange={(e) =>
                                        navigate({ event: e.target.value })
                                    }
                                    className={selectClass}
                                >
                                    <option value="">Semua perubahan</option>
                                    <option value="created">Dibuat</option>
                                    <option value="updated">Diubah</option>
                                    <option value="deleted">Dihapus</option>
                                </select>
                                <select
                                    aria-label="Filter jenis data"
                                    value={filters.type}
                                    onChange={(e) =>
                                        navigate({ type: e.target.value })
                                    }
                                    className={selectClass}
                                >
                                    <option value="">Semua data</option>
                                    {recordTypes.map((t) => (
                                        <option key={t.value} value={t.value}>
                                            {t.label}
                                        </option>
                                    ))}
                                </select>
                            </>
                        ) : (
                            <>
                                <select
                                    aria-label="Filter jenis"
                                    value={filters.kind}
                                    onChange={(e) =>
                                        navigate({ kind: e.target.value })
                                    }
                                    className={selectClass}
                                >
                                    <option value="">Semua jenis</option>
                                    <option value="baru">Baru</option>
                                    <option value="edit">Edit</option>
                                    <option value="hapus">Hapus</option>
                                </select>
                                <select
                                    aria-label="Filter modul"
                                    value={filters.module}
                                    onChange={(e) =>
                                        navigate({ module: e.target.value })
                                    }
                                    className={selectClass}
                                >
                                    <option value="">Semua modul</option>
                                    {modules.map((m) => (
                                        <option key={m} value={m}>
                                            {m}
                                        </option>
                                    ))}
                                </select>
                            </>
                        )}

                        <select
                            aria-label="Filter orang"
                            value={filters.actor_id}
                            onChange={(e) =>
                                navigate({ actor_id: e.target.value })
                            }
                            className={selectClass}
                        >
                            <option value="">Semua orang</option>
                            {actors.map((a) => (
                                <option key={a.id} value={String(a.id)}>
                                    {a.name}
                                </option>
                            ))}
                        </select>

                        <input
                            type="date"
                            aria-label="Dari tanggal"
                            value={filters.from}
                            onChange={(e) => navigate({ from: e.target.value })}
                            className={selectClass}
                        />
                        <input
                            type="date"
                            aria-label="Sampai tanggal"
                            value={filters.to}
                            onChange={(e) => navigate({ to: e.target.value })}
                            className={selectClass}
                        />

                        {hasFilter && (
                            <button
                                type="button"
                                onClick={reset}
                                className="flex h-9 items-center gap-1.5 rounded-xl border border-border-subtle bg-surface px-3 text-xs font-medium text-text-muted transition-colors hover:bg-surface-muted"
                            >
                                <RotateCcw className="size-3.5" />
                                Reset
                            </button>
                        )}
                    </div>
                </section>

                <section className={cardClass}>
                    {tab === "data" ? (
                        <RecordList records={records} />
                    ) : (
                        <EventList events={events} />
                    )}
                    {page && page.last_page > 1 && (
                        <Pager links={page.links} />
                    )}
                </section>
            </div>
        </>
    );
}

function EmptyState({ text }: { text: string }) {
    return (
        <div className="flex flex-col items-center gap-2 py-12 text-center">
            <History className="size-8 text-text-muted/50" />
            <p className="text-sm text-text-muted">{text}</p>
        </div>
    );
}

function EventList({ events }: { events: Paginated<ActivityLogItem> | null }) {
    if (!events || events.data.length === 0) {
        return <EmptyState text="Belum ada aktivitas yang cocok." />;
    }

    return (
        <ul className="divide-y divide-border-subtle">
            {events.data.map((e) => {
                const badge = KIND_BADGE[e.kind];
                const row = (
                    <div className="flex flex-col gap-1.5 py-3 sm:flex-row sm:items-start sm:gap-3 sm:py-2.5">
                        <div className="flex items-center justify-between gap-2 sm:block">
                            <span
                                className={`inline-block shrink-0 rounded-md border px-2 py-0.5 text-[10px] font-semibold ${badge.className}`}
                            >
                                {badge.label}
                            </span>
                            <span className="shrink-0 text-[11px] tabular-nums text-text-muted sm:hidden">
                                {formatDateTime(e.created_at)}
                            </span>
                        </div>
                        <div className="min-w-0 flex-1">
                            <p className="break-words text-[13px] text-text-primary">
                                {e.message}
                            </p>
                            <p className="mt-0.5 text-[11px] text-text-muted">
                                <span className="font-semibold text-text-secondary">
                                    {e.actor}
                                </span>
                                {e.actor_role ? ` · ${e.actor_role}` : ""}
                                {" · "}
                                {e.module}
                            </p>
                        </div>
                        <span className="hidden shrink-0 text-[11px] tabular-nums text-text-muted sm:inline">
                            {formatDateTime(e.created_at)}
                        </span>
                    </div>
                );

                return (
                    <li key={e.id}>
                        {e.link ? (
                            <Link
                                href={e.link}
                                className="block rounded-lg px-1 transition-colors hover:bg-surface-muted"
                            >
                                {row}
                            </Link>
                        ) : (
                            <div className="px-1">{row}</div>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

function RecordList({
    records,
}: {
    records: Paginated<RecordHistoryItem> | null;
}) {
    if (!records || records.data.length === 0) {
        return (
            <EmptyState text="Belum ada riwayat data. Perubahan baru akan tercatat mulai sekarang." />
        );
    }

    return (
        <div className="divide-y divide-border-subtle px-1">
            {records.data.map((item) => (
                <RecordHistoryEntry key={item.id} item={item} showLabel />
            ))}
        </div>
    );
}

function Pager({ links }: { links: PaginatorLink[] }) {
    return (
        <div className="flex flex-wrap items-center justify-center gap-1.5 pt-3">
            {links.map((link, idx) => (
                <Link
                    key={idx}
                    href={link.url ?? "#"}
                    preserveScroll
                    preserveState
                    className={`rounded-lg px-3 py-1.5 text-xs font-medium ${
                        link.active
                            ? "bg-navy text-white"
                            : link.url
                              ? "border border-border-subtle bg-surface text-text-primary hover:bg-surface-muted"
                              : "pointer-events-none text-text-muted/50"
                    }`}
                    dangerouslySetInnerHTML={{ __html: link.label }}
                />
            ))}
        </div>
    );
}
