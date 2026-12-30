import { Link } from "@inertiajs/react";
import {
    CalendarClock,
    CalendarDays,
    History,
    Radio,
    Search,
    UserRound,
} from "lucide-react";
import { useMemo, useState } from "react";
import { RecordHistoryButton } from "@/components/record-history";

export type ScheduleAuditLiveSlot = {
    id: number;
    slot_date: string | null;
    start_hour: number;
    end_hour: number;
    lane: string;
    lane_label: string;
    crew_name: string | null;
    location: string | null;
    note: string | null;
    created_by_name: string | null;
    created_at: string | null;
    updated_by_name: string | null;
    updated_at: string | null;
};

export type ScheduleAuditContentItem = {
    id: number;
    post_date: string | null;
    post_time: string | null;
    creator_name: string | null;
    title: string;
    platforms: string[];
    status: string;
    approval_status: string | null;
    created_by_name: string | null;
    created_at: string | null;
    updated_by_name: string | null;
    updated_at: string | null;
    approved_by_name: string | null;
};

export type ScheduleAuditLogRow = {
    key: string;
    kind: "live" | "content";
    action: string;
    summary: string;
    affected_date: string | null;
    actor: string;
    at: string | null;
};

export type ScheduleAuditData = {
    live_slots: ScheduleAuditLiveSlot[];
    content_items: ScheduleAuditContentItem[];
    logs: ScheduleAuditLogRow[];
};

const hh = (h: number) => `${String(h).padStart(2, "0")}.00`;

function formatIsoDate(iso: string | null): string {
    if (!iso) return "-";
    const d = new Date(`${iso}T00:00:00+07:00`);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleDateString("id-ID", {
        weekday: "short",
        day: "numeric",
        month: "short",
        year: "numeric",
        timeZone: "Asia/Jakarta",
    });
}

const LANE_BADGE: Record<string, string> = {
    tiktok: "border-rose-200 bg-rose-50 text-rose-800",
    shopee: "border-orange-200 bg-orange-50 text-orange-800",
    external: "border-violet-200 bg-violet-50 text-violet-800",
    content: "border-sky-200 bg-sky-50 text-sky-800",
    break: "border-stone-200 bg-stone-100 text-stone-700",
    operator: "border-emerald-200 bg-emerald-50 text-emerald-800",
};

const ACTION_BADGE: Record<string, string> = {
    tambah: "border-emerald-200 bg-emerald-50 text-emerald-800",
    create: "border-emerald-200 bg-emerald-50 text-emerald-800",
    ubah: "border-sky-200 bg-sky-50 text-sky-800",
    update: "border-sky-200 bg-sky-50 text-sky-800",
    status: "border-indigo-200 bg-indigo-50 text-indigo-800",
    hapus: "border-rose-200 bg-rose-50 text-rose-800",
    delete: "border-rose-200 bg-rose-50 text-rose-800",
    salin: "border-violet-200 bg-violet-50 text-violet-800",
    import: "border-amber-200 bg-amber-50 text-amber-800",
    shift: "border-indigo-200 bg-indigo-50 text-indigo-800",
    crew: "border-stone-200 bg-stone-100 text-stone-700",
};

export function ScheduleAuditTab({
    data,
    canOpenNot,
}: {
    data: ScheduleAuditData;
    canOpenNot: boolean;
}) {
    const [subTab, setSubTab] = useState<"live" | "content" | "logs">("live");
    const [actorFilter, setActorFilter] = useState("all");
    const [search, setSearch] = useState("");

    const actors = useMemo(() => {
        const names = new Set<string>();
        data.live_slots.forEach((s) => {
            if (s.created_by_name) names.add(s.created_by_name);
            if (s.updated_by_name) names.add(s.updated_by_name);
        });
        data.content_items.forEach((c) => {
            if (c.created_by_name) names.add(c.created_by_name);
            if (c.updated_by_name) names.add(c.updated_by_name);
        });
        data.logs.forEach((l) => {
            if (l.actor) names.add(l.actor);
        });
        return Array.from(names).sort((a, b) => a.localeCompare(b, "id"));
    }, [data]);

    const q = search.trim().toLowerCase();

    const filteredLive = useMemo(
        () =>
            data.live_slots.filter((s) => {
                if (
                    actorFilter !== "all" &&
                    s.created_by_name !== actorFilter &&
                    s.updated_by_name !== actorFilter
                ) {
                    return false;
                }
                if (!q) return true;
                return `${s.crew_name ?? ""} ${s.lane_label} ${s.location ?? ""} ${s.note ?? ""} ${s.created_by_name ?? ""} ${s.updated_by_name ?? ""} ${s.slot_date ?? ""}`
                    .toLowerCase()
                    .includes(q);
            }),
        [data.live_slots, actorFilter, q],
    );

    const filteredContent = useMemo(
        () =>
            data.content_items.filter((c) => {
                if (
                    actorFilter !== "all" &&
                    c.created_by_name !== actorFilter &&
                    c.updated_by_name !== actorFilter
                ) {
                    return false;
                }
                if (!q) return true;
                return `${c.title} ${c.creator_name ?? ""} ${c.status} ${c.platforms.join(" ")} ${c.created_by_name ?? ""} ${c.updated_by_name ?? ""} ${c.post_date ?? ""}`
                    .toLowerCase()
                    .includes(q);
            }),
        [data.content_items, actorFilter, q],
    );

    const filteredLogs = useMemo(
        () =>
            data.logs.filter((l) => {
                if (actorFilter !== "all" && l.actor !== actorFilter) {
                    return false;
                }
                if (!q) return true;
                return `${l.summary} ${l.actor} ${l.action} ${l.kind} ${l.affected_date ?? ""}`
                    .toLowerCase()
                    .includes(q);
            }),
        [data.logs, actorFilter, q],
    );

    return (
        <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface shadow-xs">
            <div className="flex flex-wrap items-center justify-between gap-2.5 border-b border-border-subtle bg-surface-muted/40 px-4 py-3">
                <div className="min-w-0">
                    <h2 className="text-[14px] font-semibold text-text-primary">
                        Jadwal LIVE, Jadwal Konten, dan Riwayat Penginput
                    </h2>
                    <p className="mt-0.5 text-[12px] text-text-muted">
                        Transparan untuk Karyawan, Owner, dan Administrator:
                        lihat siapa yang menginput serta mengubah setiap jadwal.
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-1.5">
                    {canOpenNot && (
                        <>
                            <Link
                                href="/tasks?mode=live"
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-navy hover:bg-surface-muted"
                            >
                                <Radio className="h-3.5 w-3.5 text-rose-600" />
                                Kelola Jadwal LIVE
                            </Link>
                            <Link
                                href="/tasks?mode=content"
                                className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-navy hover:bg-surface-muted"
                            >
                                <CalendarDays className="h-3.5 w-3.5" />
                                Kelola Jadwal Konten
                            </Link>
                        </>
                    )}
                    <Link
                        href="/riwayat-aktivitas"
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-semibold text-text-primary hover:bg-surface-muted"
                    >
                        <History className="h-3.5 w-3.5" />
                        Log Lengkap
                    </Link>
                </div>
            </div>

            <div className="flex flex-wrap items-center gap-2 border-b border-border-subtle px-4 py-2.5">
                <div
                    role="tablist"
                    aria-label="Pilih daftar jadwal"
                    className="flex w-full flex-wrap gap-0.5 rounded-lg border border-border-subtle bg-surface-muted p-0.5 sm:inline-flex sm:w-auto sm:flex-nowrap"
                >
                    {(
                        [
                            ["live", `Jadwal LIVE (${filteredLive.length})`],
                            [
                                "content",
                                `Jadwal Konten (${filteredContent.length})`,
                            ],
                            ["logs", `Riwayat Input (${filteredLogs.length})`],
                        ] as const
                    ).map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={subTab === key}
                            onClick={() => setSubTab(key)}
                            className={`h-8 flex-1 rounded-md px-2 text-[11.5px] font-semibold whitespace-nowrap sm:h-7 sm:flex-none sm:px-2.5 sm:text-xs ${
                                subTab === key
                                    ? "bg-surface text-text-primary shadow-xs"
                                    : "text-text-muted hover:text-text-primary"
                            }`}
                        >
                            {label}
                        </button>
                    ))}
                </div>

                <div className="flex w-full flex-wrap items-center gap-2 sm:ml-auto sm:w-auto">
                    <label className="relative min-w-[180px] flex-1 sm:w-56 sm:flex-none">
                        <span className="sr-only">Cari jadwal atau nama</span>
                        <Search className="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
                        <input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari host, judul, penginput..."
                            className="h-8 w-full rounded-lg border border-border-subtle bg-surface pr-2.5 pl-8 text-xs outline-none focus:border-navy"
                        />
                    </label>
                    <select
                        aria-label="Filter penginput"
                        value={actorFilter}
                        onChange={(e) => setActorFilter(e.target.value)}
                        className="h-8 rounded-lg border border-border-subtle bg-surface px-2.5 text-xs font-medium text-text-primary outline-none focus:border-navy"
                    >
                        <option value="all">Semua penginput</option>
                        {actors.map((name) => (
                            <option key={name} value={name}>
                                {name}
                            </option>
                        ))}
                    </select>
                </div>
            </div>

            <div className="p-3 sm:p-4">
                {subTab === "live" && (
                    <>
                        {filteredLive.length === 0 ? (
                            <p className="rounded-xl border border-dashed border-border-subtle p-8 text-center text-xs text-text-muted">
                                Belum ada jadwal LIVE dalam 14 hari terakhir
                                hingga mendatang yang cocok dengan filter.
                            </p>
                        ) : (
                            <>
                                <div className="space-y-2.5 md:hidden">
                                    {filteredLive.map((s) => (
                                        <div
                                            key={s.id}
                                            className="rounded-xl border border-border-subtle bg-surface p-3 text-xs"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div>
                                                    <p className="font-semibold text-navy">
                                                        {formatIsoDate(
                                                            s.slot_date,
                                                        )}{" "}
                                                        · {hh(s.start_hour)} –{" "}
                                                        {hh(s.end_hour)} WIB
                                                    </p>
                                                    <p className="mt-0.5 text-sm font-semibold text-text-primary">
                                                        {s.crew_name ??
                                                            "Host belum diisi"}
                                                    </p>
                                                </div>
                                                <span
                                                    className={`shrink-0 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${LANE_BADGE[s.lane] ?? "border-border-subtle bg-surface-muted text-text-primary"}`}
                                                >
                                                    {s.lane_label}
                                                </span>
                                            </div>
                                            {(s.location || s.note) && (
                                                <p className="mt-1 text-[11px] text-text-muted">
                                                    {[s.location, s.note]
                                                        .filter(Boolean)
                                                        .join(" · ")}
                                                </p>
                                            )}
                                            <div className="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle pt-2 text-[11px] text-text-muted">
                                                <div className="min-w-0">
                                                    <p className="flex items-center gap-1 font-medium text-text-primary">
                                                        <UserRound className="h-3 w-3 shrink-0 text-navy" />
                                                        Input:{" "}
                                                        {s.created_by_name ??
                                                            "Impor spreadsheet"}
                                                        {s.created_at
                                                            ? ` (${s.created_at})`
                                                            : ""}
                                                    </p>
                                                    {s.updated_by_name &&
                                                        s.updated_by_name !==
                                                            s.created_by_name && (
                                                            <p className="text-[10.5px] text-text-muted">
                                                                Diubah:{" "}
                                                                {
                                                                    s.updated_by_name
                                                                }{" "}
                                                                ({s.updated_at})
                                                            </p>
                                                        )}
                                                </div>
                                                <RecordHistoryButton
                                                    type="slot-live"
                                                    id={s.id}
                                                    label="Riwayat"
                                                />
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                                    <table className="w-full min-w-[780px] border-collapse text-left text-xs">
                                        <thead className="bg-surface-muted/70 text-[11px] font-semibold text-text-muted">
                                            <tr>
                                                <th className="px-3 py-2">
                                                    Tanggal dan Jam
                                                </th>
                                                <th className="px-3 py-2">
                                                    Kanal / Kolom
                                                </th>
                                                <th className="px-3 py-2">
                                                    Host / Crew
                                                </th>
                                                <th className="px-3 py-2">
                                                    Diinput oleh
                                                </th>
                                                <th className="px-3 py-2">
                                                    Terakhir diubah
                                                </th>
                                                <th className="px-3 py-2 text-right">
                                                    Riwayat
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border-subtle">
                                            {filteredLive.map((s) => (
                                                <tr
                                                    key={s.id}
                                                    className="hover:bg-surface-muted/40"
                                                >
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <p className="font-semibold text-text-primary">
                                                            {formatIsoDate(
                                                                s.slot_date,
                                                            )}
                                                        </p>
                                                        <p className="text-[11px] text-text-muted tabular-nums">
                                                            {hh(s.start_hour)} –{" "}
                                                            {hh(s.end_hour)} WIB
                                                        </p>
                                                    </td>
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <span
                                                            className={`inline-block rounded-full border px-2 py-0.5 text-[10.5px] font-semibold ${LANE_BADGE[s.lane] ?? "border-border-subtle bg-surface-muted text-text-primary"}`}
                                                        >
                                                            {s.lane_label}
                                                        </span>
                                                    </td>
                                                    <td className="px-3 py-2.5">
                                                        <p className="font-semibold text-text-primary">
                                                            {s.crew_name ??
                                                                "Belum diisi"}
                                                        </p>
                                                        {(s.location ||
                                                            s.note) && (
                                                            <p className="max-w-52 truncate text-[11px] text-text-muted">
                                                                {[
                                                                    s.location,
                                                                    s.note,
                                                                ]
                                                                    .filter(
                                                                        Boolean,
                                                                    )
                                                                    .join(
                                                                        " · ",
                                                                    )}
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <p className="font-medium text-text-primary">
                                                            {s.created_by_name ??
                                                                "Impor spreadsheet"}
                                                        </p>
                                                        {s.created_at && (
                                                            <p className="text-[11px] text-text-muted tabular-nums">
                                                                {s.created_at}
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <p className="font-medium text-text-secondary">
                                                            {s.updated_by_name ??
                                                                s.created_by_name ??
                                                                "-"}
                                                        </p>
                                                        {s.updated_at && (
                                                            <p className="text-[11px] text-text-muted tabular-nums">
                                                                {s.updated_at}
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                                        <RecordHistoryButton
                                                            type="slot-live"
                                                            id={s.id}
                                                            label="Riwayat"
                                                        />
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </>
                        )}
                    </>
                )}

                {subTab === "content" && (
                    <>
                        {filteredContent.length === 0 ? (
                            <p className="rounded-xl border border-dashed border-border-subtle p-8 text-center text-xs text-text-muted">
                                Belum ada jadwal konten yang cocok dengan
                                filter.
                            </p>
                        ) : (
                            <>
                                <div className="space-y-2.5 md:hidden">
                                    {filteredContent.map((c) => (
                                        <div
                                            key={c.id}
                                            className="rounded-xl border border-border-subtle bg-surface p-3 text-xs"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="text-[11px] font-semibold text-navy">
                                                        {formatIsoDate(
                                                            c.post_date,
                                                        )}
                                                        {c.post_time
                                                            ? ` · ${c.post_time} WIB`
                                                            : ""}{" "}
                                                        ·{" "}
                                                        {c.creator_name ?? "-"}
                                                    </p>
                                                    <p className="mt-0.5 line-clamp-2 font-semibold text-text-primary">
                                                        {c.title}
                                                    </p>
                                                </div>
                                                <span className="shrink-0 rounded-full border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-bold text-text-primary">
                                                    {c.status}
                                                </span>
                                            </div>
                                            <div className="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle pt-2 text-[11px] text-text-muted">
                                                <div className="min-w-0">
                                                    <p className="flex items-center gap-1 font-medium text-text-primary">
                                                        <UserRound className="h-3 w-3 shrink-0 text-navy" />
                                                        Input:{" "}
                                                        {c.created_by_name ??
                                                            "Impor Excel"}
                                                        {c.created_at
                                                            ? ` (${c.created_at})`
                                                            : ""}
                                                    </p>
                                                    {c.updated_by_name &&
                                                        c.updated_by_name !==
                                                            c.created_by_name && (
                                                            <p className="text-[10.5px] text-text-muted">
                                                                Diubah:{" "}
                                                                {
                                                                    c.updated_by_name
                                                                }{" "}
                                                                ({c.updated_at})
                                                            </p>
                                                        )}
                                                </div>
                                                <RecordHistoryButton
                                                    type="rencana-konten"
                                                    id={c.id}
                                                    label="Riwayat"
                                                />
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                                    <table className="w-full min-w-[820px] border-collapse text-left text-xs">
                                        <thead className="bg-surface-muted/70 text-[11px] font-semibold text-text-muted">
                                            <tr>
                                                <th className="px-3 py-2">
                                                    Tanggal Post
                                                </th>
                                                <th className="px-3 py-2">
                                                    Creator dan Konten
                                                </th>
                                                <th className="px-3 py-2">
                                                    Status
                                                </th>
                                                <th className="px-3 py-2">
                                                    Diinput oleh
                                                </th>
                                                <th className="px-3 py-2">
                                                    Terakhir diubah
                                                </th>
                                                <th className="px-3 py-2 text-right">
                                                    Riwayat
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-border-subtle">
                                            {filteredContent.map((c) => (
                                                <tr
                                                    key={c.id}
                                                    className="hover:bg-surface-muted/40"
                                                >
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <p className="font-semibold text-text-primary">
                                                            {formatIsoDate(
                                                                c.post_date,
                                                            )}
                                                        </p>
                                                        {c.post_time && (
                                                            <p className="text-[11px] text-text-muted tabular-nums">
                                                                {c.post_time}{" "}
                                                                WIB
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="max-w-72 px-3 py-2.5">
                                                        <p className="truncate font-semibold text-text-primary">
                                                            {c.title}
                                                        </p>
                                                        <p className="text-[11px] text-text-muted">
                                                            {c.creator_name ??
                                                                "TIM"}{" "}
                                                            ·{" "}
                                                            {c.platforms.join(
                                                                ", ",
                                                            ) || "-"}
                                                        </p>
                                                    </td>
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <span className="inline-block rounded-full border border-border-subtle bg-surface-muted px-2 py-0.5 text-[10px] font-bold text-text-primary">
                                                            {c.status}
                                                        </span>
                                                        {c.approved_by_name && (
                                                            <p className="mt-0.5 text-[10.5px] text-emerald-700">
                                                                ACC:{" "}
                                                                {
                                                                    c.approved_by_name
                                                                }
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <p className="font-medium text-text-primary">
                                                            {c.created_by_name ??
                                                                "Impor Excel"}
                                                        </p>
                                                        {c.created_at && (
                                                            <p className="text-[11px] text-text-muted tabular-nums">
                                                                {c.created_at}
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 whitespace-nowrap">
                                                        <p className="font-medium text-text-secondary">
                                                            {c.updated_by_name ??
                                                                c.created_by_name ??
                                                                "-"}
                                                        </p>
                                                        {c.updated_at && (
                                                            <p className="text-[11px] text-text-muted tabular-nums">
                                                                {c.updated_at}
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-3 py-2.5 text-right whitespace-nowrap">
                                                        <RecordHistoryButton
                                                            type="rencana-konten"
                                                            id={c.id}
                                                            label="Riwayat"
                                                        />
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </>
                        )}
                    </>
                )}

                {subTab === "logs" && (
                    <>
                        {filteredLogs.length === 0 ? (
                            <p className="rounded-xl border border-dashed border-border-subtle p-8 text-center text-xs text-text-muted">
                                Belum ada log input jadwal yang cocok.
                            </p>
                        ) : (
                            <ol className="divide-y divide-border-subtle rounded-xl border border-border-subtle">
                                {filteredLogs.map((l) => (
                                    <li
                                        key={l.key}
                                        className="flex flex-wrap items-start gap-2.5 px-3 py-2.5 text-xs"
                                    >
                                        <span
                                            className={`mt-0.5 inline-flex shrink-0 items-center gap-1 rounded-md border px-2 py-0.5 text-[10px] font-semibold ${
                                                l.kind === "live"
                                                    ? "border-rose-200 bg-rose-50 text-rose-800"
                                                    : "border-indigo-200 bg-indigo-50 text-indigo-800"
                                            }`}
                                        >
                                            {l.kind === "live" ? (
                                                <CalendarClock className="h-3 w-3" />
                                            ) : (
                                                <CalendarDays className="h-3 w-3" />
                                            )}
                                            {l.kind === "live"
                                                ? "Jadwal LIVE"
                                                : "Jadwal Konten"}
                                        </span>
                                        <span
                                            className={`mt-0.5 shrink-0 rounded-md border px-1.5 py-0.5 text-[10px] font-semibold uppercase ${ACTION_BADGE[l.action] ?? "border-border-subtle bg-surface-muted text-text-secondary"}`}
                                        >
                                            {l.action}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="text-text-primary">
                                                {l.summary}
                                            </p>
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                Oleh{" "}
                                                <span className="font-semibold text-text-primary">
                                                    {l.actor}
                                                </span>
                                                {l.at ? ` · ${l.at} WIB` : ""}
                                                {l.affected_date
                                                    ? ` · Tanggal jadwal: ${formatIsoDate(l.affected_date)}`
                                                    : ""}
                                            </p>
                                        </div>
                                    </li>
                                ))}
                            </ol>
                        )}
                    </>
                )}
            </div>
        </section>
    );
}
