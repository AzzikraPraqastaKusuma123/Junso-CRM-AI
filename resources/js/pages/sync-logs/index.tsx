import { Head, router, usePage } from '@inertiajs/react';
import { Pagination } from '@/components/ui';
import { formatDateTime, statusBadgeClass } from '@/lib/format';
import type { Paginated, SharedProps } from '@/types';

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
    filters: { channel_id: string; status: string; direction: string };
};

export default function SyncLogsIndex() {
    const { logs, channels, filters } = usePage<SyncLogsProps>().props;

    const navigate = (patch: Partial<SyncLogsProps['filters']>) => {
        router.get(
            '/sync-logs',
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Log Sinkronisasi" />

            <div className="space-y-5">
                <div>
                    <p className="text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                        Audit Integrasi & Webhook
                    </p>
                    <h1 className="font-display text-3xl font-medium text-navy">
                        Log Sinkronisasi
                    </h1>
                </div>

                <div className="flex flex-wrap gap-3 border border-border-subtle bg-surface p-3 text-xs">
                    <select
                        value={filters.channel_id}
                        onChange={(e) =>
                            navigate({ channel_id: e.target.value })
                        }
                        className="border border-border-subtle px-3 py-1.5 outline-none focus:border-navy"
                    >
                        <option value="all">Semua Kanal</option>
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
                        className="border border-border-subtle px-3 py-1.5 outline-none focus:border-navy"
                    >
                        <option value="all">Semua Arah</option>
                        <option value="inbound">Inbound</option>
                        <option value="outbound">Outbound</option>
                    </select>

                    <select
                        value={filters.status}
                        onChange={(e) => navigate({ status: e.target.value })}
                        className="border border-border-subtle px-3 py-1.5 outline-none focus:border-navy"
                    >
                        <option value="all">Semua Status</option>
                        <option value="success">Success</option>
                        <option value="failed">Failed</option>
                        <option value="skipped">Skipped</option>
                    </select>
                </div>

                <div className="overflow-x-auto border border-border-subtle bg-surface">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted text-[10px] tracking-[0.12em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Waktu</th>
                                <th className="px-4 py-3">Kanal</th>
                                <th className="px-4 py-3">Arah</th>
                                <th className="px-4 py-3">Topik</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Pesan</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {logs.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada log sinkronisasi.
                                    </td>
                                </tr>
                            ) : (
                                logs.data.map((log) => (
                                    <tr key={log.id}>
                                        <td className="px-4 py-3 whitespace-nowrap text-text-muted">
                                            {formatDateTime(log.created_at)}
                                        </td>
                                        <td className="px-4 py-3 font-medium">
                                            {log.channel_name}
                                        </td>
                                        <td className="px-4 py-3 uppercase">
                                            {log.direction}
                                        </td>
                                        <td className="px-4 py-3 font-mono text-navy">
                                            {log.topic}
                                            {log.external_id
                                                ? ` (${log.external_id})`
                                                : ''}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block border px-2 py-0.5 text-[10px] font-medium uppercase ${statusBadgeClass(log.status)}`}
                                            >
                                                {log.status}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {log.message || '—'}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination links={logs.links} lastPage={logs.last_page} />
            </div>
        </>
    );
}
