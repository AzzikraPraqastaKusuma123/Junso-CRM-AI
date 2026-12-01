import { Head, Link, usePage } from '@inertiajs/react';
import { show } from '@/actions/App/Http/Controllers/Admin/MemberController';
import { Pagination } from '@/components/pagination';
import { dashboard } from '@/routes/admin';
import { index as membersRoute } from '@/routes/admin/members';
import type { AdminMembersIndexProps } from '@/types/admin';

function formatDate(value: string | null): string {
    return value
        ? new Date(value).toLocaleDateString('id-ID', { dateStyle: 'medium' })
        : '—';
}

export default function AdminMembersIndex() {
    const { members } = usePage<AdminMembersIndexProps>().props;

    return (
        <>
            <Head title="Member" />

            <div className="flex flex-1 flex-col gap-5 p-4 md:p-6">
                <h1 className="font-display text-2xl font-medium text-navy">
                    Member Junso Club
                </h1>

                <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Nama</th>
                                <th className="px-4 py-3">Email</th>
                                <th className="px-4 py-3 text-right">
                                    Pesanan
                                </th>
                                <th className="px-4 py-3 text-right">Poin</th>
                                <th className="px-4 py-3">Bergabung</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {members.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada member.
                                    </td>
                                </tr>
                            ) : (
                                members.data.map((member) => (
                                    <tr
                                        key={member.id}
                                        className="hover:bg-surface-muted"
                                    >
                                        <td className="px-4 py-3 font-medium text-text-primary">
                                            {member.name}
                                            {member.is_admin && (
                                                <span className="ml-2 bg-navy px-1.5 py-0.5 text-[9px] font-medium tracking-[0.08em] text-white uppercase">
                                                    Admin
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {member.email}
                                        </td>
                                        <td className="px-4 py-3 text-right text-text-primary">
                                            {member.orders_count}
                                        </td>
                                        <td className="px-4 py-3 text-right font-medium text-navy">
                                            {member.points_balance}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {formatDate(member.joined_at)}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <Link
                                                href={show(member.id).url}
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
                    links={members.links}
                    lastPage={members.last_page}
                />
            </div>
        </>
    );
}

AdminMembersIndex.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Member', href: membersRoute() },
    ],
};
