import { Head, Link, router, usePage } from '@inertiajs/react';
import { show } from '@/actions/App/Http/Controllers/Admin/MembershipController';
import { Pagination } from '@/components/pagination';
import { dashboard } from '@/routes/admin';
import { index as membershipsRoute } from '@/routes/admin/memberships';
import type { AdminMembershipsIndexProps } from '@/types/admin';

function formatDate(value: string | null): string {
    return value
        ? new Date(value).toLocaleDateString('id-ID', { dateStyle: 'medium' })
        : '—';
}

const statusStyle: Record<string, string> = {
    pending: 'bg-amber-100 text-amber-800',
    active: 'bg-emerald-100 text-emerald-800',
    expired: 'bg-gray-100 text-gray-600',
    rejected: 'bg-red-100 text-red-700',
};

export default function AdminMembershipsIndex() {
    const { memberships, filter, statuses } =
        usePage<AdminMembershipsIndexProps>().props;

    const setStatus = (status: string) => {
        router.get(membershipsRoute().url, status ? { status } : {}, {
            preserveScroll: true,
            preserveState: true,
        });
    };

    return (
        <>
            <Head title="Keanggotaan" />

            <div className="flex flex-1 flex-col gap-5 p-4 md:p-6">
                <h1 className="font-display text-2xl font-medium text-navy">
                    Junso Skin Club
                </h1>

                {/* Filter status */}
                <div className="flex flex-wrap gap-1">
                    <button
                        type="button"
                        onClick={() => setStatus('')}
                        className={`border px-3 py-1.5 text-[11px] font-medium tracking-[0.1em] uppercase ${
                            filter.status === ''
                                ? 'border-navy bg-navy text-white'
                                : 'border-border-subtle text-text-muted hover:border-navy'
                        }`}
                    >
                        Semua
                    </button>
                    {statuses.map((s) => (
                        <button
                            key={s.value}
                            type="button"
                            onClick={() => setStatus(s.value)}
                            className={`border px-3 py-1.5 text-[11px] font-medium tracking-[0.1em] uppercase ${
                                filter.status === s.value
                                    ? 'border-navy bg-navy text-white'
                                    : 'border-border-subtle text-text-muted hover:border-navy'
                            }`}
                        >
                            {s.label}
                        </button>
                    ))}
                </div>

                <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Nama</th>
                                <th className="px-4 py-3">No. Kartu</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Daftar</th>
                                <th className="px-4 py-3">Berlaku s/d</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {memberships.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada pendaftaran.
                                    </td>
                                </tr>
                            ) : (
                                memberships.data.map((m) => (
                                    <tr
                                        key={m.id}
                                        className="hover:bg-surface-muted"
                                    >
                                        <td className="px-4 py-3 font-medium text-text-primary">
                                            {m.name}
                                            <span className="block text-xs font-normal text-text-muted">
                                                {m.email}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 font-mono text-text-muted">
                                            {m.member_no ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block px-2 py-0.5 text-[10px] font-medium tracking-[0.08em] uppercase ${
                                                    statusStyle[m.status] ??
                                                    'bg-gray-100 text-gray-600'
                                                }`}
                                            >
                                                {m.status_label}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {formatDate(m.applied_at)}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {formatDate(m.expires_at)}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <Link
                                                href={show(m.id).url}
                                                className="text-[12px] font-medium tracking-[0.1em] text-navy uppercase hover:underline"
                                            >
                                                Detail
                                            </Link>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination
                    links={memberships.links}
                    lastPage={memberships.last_page}
                />
            </div>
        </>
    );
}

AdminMembershipsIndex.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Keanggotaan', href: membershipsRoute() },
    ],
};
