import { Head, router, usePage } from "@inertiajs/react";
import { Search } from "lucide-react";
import { useState } from "react";
import { PageHeader, Pagination } from "@/components/ui";
import { formatDateTime, statusBadgeClass } from "@/lib/format";
import type { Paginated, SharedProps } from "@/types";

type LogRow = {
    id: number;
    channel_name: string;
    direction: string;
    topic: string;
    external_id: string | null;
    status: string;
    message: string | null;
    created_at: string | null;
};

type SyncLogsProps = SharedProps & {
    logs: Paginated<LogRow>;
    channels: Array<{ id: number; name: string }>;
    syncSummary?: {
        success_24h: number;
        failed_24h: number;
        web_source_url: string;
        web_last_synced_at: string | null;
    };
    filters: {
        channel_id: string;
        status: string;
        direction: string;
        search?: string;
    };
};

export default function SyncLogsIndex() {
    const { logs, channels, syncSummary, filters } =
        usePage<SyncLogsProps>().props;
    const [search, setSearch] = useState(filters.search ?? "");

    const navigate = (patch: Partial<SyncLogsProps["filters"]>) => {
        router.get(
            "/sync-logs",
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    const humanDirection = (dir: string) =>
        dir === "inbound"
            ? "Data Masuk"
            : dir === "outbound"
              ? "Kirim Keluar"
              : dir;

    const humanStatus = (st: string) =>
        st === "success"
            ? "Berhasil"
            : st === "failed"
              ? "Gagal"
              : st === "skipped"
                ? "Dilewati"
                : st;

    return (
        <>
            <Head title="Riwayat Sinkronisasi" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Log Sinkronisasi"
                    description="Log sukses disimpan 30 hari, log gagal 90 hari, lalu dibersihkan otomatis."
                />

                {syncSummary && (
                    <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                        <div className="rounded-[10px] border border-border-subtle bg-surface p-3.5">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Sinkron Berhasil (24 Jam)
                            </p>
                            <p className="tabular-nums mt-1 text-lg font-semibold text-emerald-700">
                                {syncSummary.success_24h} log
                            </p>
                        </div>
                        <div className="rounded-[10px] border border-border-subtle bg-surface p-3.5">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Kendala Sinkron (24 Jam)
                            </p>
                            <p className="tabular-nums mt-1 text-lg font-semibold text-rose-700">
                                {syncSummary.failed_24h} log
                            </p>
                        </div>
                        <div className="rounded-[10px] border border-border-subtle bg-surface p-3.5">
                            <p className="break-all text-[11px] font-semibold text-text-muted">
                                Bridge Web ({syncSummary.web_source_url})
                            </p>
                            <p className="mt-1 text-sm font-semibold text-text-primary">
                                {formatDateTime(syncSummary.web_last_synced_at)}
                            </p>
                        </div>
                    </div>
                )}

                <div className="flex flex-wrap gap-3 rounded-[10px] border border-border-subtle bg-surface p-3 text-xs shadow-xs">
                    <select
                        value={filters.channel_id}
                        onChange={(e) =>
                            navigate({ channel_id: e.target.value })
                        }
                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-1.5 font-semibold outline-none focus:border-navy sm:w-auto"
                    >
                        <option value="all">Semua Toko</option>
                        {channels.map((c) => (
                            <option key={c.id} value={String(c.id)}>
                                {c.name}
                            </option>
                        ))}
                    </select>

                    <select
                        value={filters.direction}
                        onChange={(e) =>
                            navigate({ direction: e.target.value })
                        }
                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-1.5 font-semibold outline-none focus:border-navy sm:w-auto"
                    >
                        <option value="all">Semua Arah</option>
                        <option value="inbound">Data Masuk (Inbound)</option>
                        <option value="outbound">
                            Kirim Keluar (Outbound)
                        </option>
                    </select>

                    <select
                        value={filters.status}
                        onChange={(e) => navigate({ status: e.target.value })}
                        className="h-10 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary outline-none transition-colors duration-150 focus:border-navy sm:h-9 sm:w-auto"
                    >
                        <option value="all">Semua Status</option>
                        <option value="success">Berhasil</option>
                        <option value="failed">Gagal</option>
                        <option value="skipped">Dilewati</option>
                    </select>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            navigate({ search });
                        }}
                        className="flex flex-1 gap-2 sm:max-w-xs sm:ml-auto"
                    >
                        <div className="relative flex-1">
                            <Search className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-text-muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari topik, SKU, pesan..."
                                className="h-10 w-full rounded-lg border border-border-subtle bg-surface pr-3 pl-9 text-[13.5px] text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-9 sm:text-[13px]"
                            />
                        </div>
                        <button
                            type="submit"
                            className="inline-flex h-10 items-center justify-center rounded-lg border border-border-subtle bg-surface px-3.5 text-[13px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:h-9"
                        >
                            Cari
                        </button>
                    </form>
                </div>

                {/* Tabel Desktop */}
                <div className="hidden overflow-x-auto rounded-[10px] border border-border-subtle bg-surface md:block">
                    <table className="w-full text-left text-[13px]">
                        <thead className="border-b border-border-subtle bg-surface-muted/70 text-[12px] font-medium text-text-muted">
                            <tr>
                                <th className="px-4 py-3">Waktu</th>
                                <th className="px-4 py-3">Toko</th>
                                <th className="px-4 py-3">Arah</th>
                                <th className="px-4 py-3">Kegiatan</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Keterangan</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {logs.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-8 text-center text-text-muted"
                                    >
                                        Belum ada catatan sinkronisasi.
                                    </td>
                                </tr>
                            ) : (
                                logs.data.map((log) => (
                                    <tr
                                        key={log.id}
                                        className="hover:bg-surface-muted/40"
                                    >
                                        <td className="px-4 py-3 whitespace-nowrap text-text-muted">
                                            {formatDateTime(log.created_at)}
                                        </td>
                                        <td className="px-4 py-3 font-semibold text-text-primary">
                                            {log.channel_name}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {humanDirection(log.direction)}
                                        </td>
                                        <td className="px-4 py-3 font-mono text-navy">
                                            {log.topic}
                                            {log.external_id
                                                ? ` (${log.external_id})`
                                                : ""}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block rounded-md border px-2 py-0.5 text-[11px] font-semibold ${statusBadgeClass(log.status)}`}
                                            >
                                                {humanStatus(log.status)}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {log.message || "—"}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Kartu Mobile (< md) */}
                <div className="space-y-3 md:hidden">
                    {logs.data.length === 0 ? (
                        <div className="rounded-[10px] border border-border-subtle bg-surface p-8 text-center text-xs text-text-muted">
                            Belum ada log sinkronisasi untuk filter ini.
                        </div>
                    ) : (
                        logs.data.map((log) => (
                            <div
                                key={log.id}
                                className="rounded-[10px] border border-border-subtle bg-surface p-4 text-xs"
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="font-semibold text-text-primary">
                                        {log.channel_name} ·{" "}
                                        {humanDirection(log.direction)}
                                    </span>
                                    <span
                                        className={`shrink-0 rounded-md border px-2 py-0.5 text-[11px] font-semibold ${statusBadgeClass(log.status)}`}
                                    >
                                        {humanStatus(log.status)}
                                    </span>
                                </div>
                                <p className="mt-1 break-all font-mono text-[11px] text-navy">
                                    {log.topic}
                                    {log.external_id
                                        ? ` (${log.external_id})`
                                        : ""}
                                </p>
                                <p className="mt-1 break-words text-[11px] text-text-muted">
                                    {log.message || "—"} ·{" "}
                                    {formatDateTime(log.created_at)}
                                </p>
                            </div>
                        ))
                    )}
                </div>

                <Pagination links={logs.links} lastPage={logs.last_page} />
            </div>
        </>
    );
}
