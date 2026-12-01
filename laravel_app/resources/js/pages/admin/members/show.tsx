import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { adjustPoints } from '@/actions/App/Http/Controllers/Admin/MemberController';
import { show as orderShow } from '@/actions/App/Http/Controllers/Admin/OrderController';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as membersRoute } from '@/routes/admin/members';
import type { AdminMemberShowProps, SharedFlash } from '@/types/admin';

function formatDate(value: string | null): string {
    return value
        ? new Date(value).toLocaleString('id-ID', {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '—';
}

export default function AdminMemberShow() {
    const { member, orders, points, flash } = usePage<
        AdminMemberShowProps & SharedFlash
    >().props;

    const form = useForm<{ points: string; note: string }>({
        points: '',
        note: '',
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(adjustPoints(member.id).url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <>
            <Head title={member.name} />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <Link
                        href={membersRoute().url}
                        className="text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase hover:text-navy"
                    >
                        ← Semua Member
                    </Link>
                    <h1 className="mt-1 font-display text-2xl font-medium text-navy">
                        {member.name}
                    </h1>
                    <p className="text-sm text-text-muted">
                        {member.email} · bergabung{' '}
                        {formatDate(member.joined_at)}
                    </p>
                </div>

                {flash?.success && (
                    <p className="border border-navy bg-navy/5 px-4 py-2 text-sm text-navy">
                        {flash.success}
                    </p>
                )}

                <div className="grid gap-6 lg:grid-cols-3">
                    {/* Poin + penyesuaian */}
                    <section className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5">
                        <div>
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                Saldo Poin
                            </p>
                            <p className="mt-1 font-display text-3xl font-medium text-navy">
                                {member.points_balance}
                            </p>
                        </div>

                        <form
                            onSubmit={submit}
                            className="space-y-3 border-t border-border-subtle pt-4"
                        >
                            <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                Penyesuaian Manual
                            </p>
                            <div>
                                <input
                                    type="number"
                                    value={form.data.points}
                                    onChange={(e) =>
                                        form.setData('points', e.target.value)
                                    }
                                    placeholder="Jumlah poin (mis. 50 atau -20)"
                                    className="w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
                                />
                                {form.errors.points && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {form.errors.points}
                                    </p>
                                )}
                            </div>
                            <div>
                                <input
                                    type="text"
                                    value={form.data.note}
                                    onChange={(e) =>
                                        form.setData('note', e.target.value)
                                    }
                                    placeholder="Alasan penyesuaian"
                                    className="w-full border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
                                />
                                {form.errors.note && (
                                    <p className="mt-1 text-xs text-red-600">
                                        {form.errors.note}
                                    </p>
                                )}
                            </div>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? 'Menyimpan…' : 'Sesuaikan'}
                            </Button>
                            <p className="text-xs text-text-muted">
                                Gunakan angka negatif untuk mengurangi poin.
                            </p>
                        </form>
                    </section>

                    {/* Riwayat pesanan */}
                    <section className="rounded-xl border border-border-subtle bg-surface p-5 lg:col-span-2">
                        <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                            Riwayat Pesanan
                        </p>
                        {orders.data.length === 0 ? (
                            <p className="mt-4 text-sm text-text-muted">
                                Belum ada pesanan.
                            </p>
                        ) : (
                            <table className="mt-3 w-full text-left text-sm">
                                <tbody className="divide-y divide-border-subtle">
                                    {orders.data.map((order) => (
                                        <tr key={order.id}>
                                            <td className="py-2">
                                                <Link
                                                    href={
                                                        orderShow(order.id).url
                                                    }
                                                    className="font-medium text-navy hover:underline"
                                                >
                                                    {order.order_number}
                                                </Link>
                                                <span className="block text-xs text-text-muted">
                                                    {order.status_label} ·{' '}
                                                    {formatDate(
                                                        order.created_at,
                                                    )}
                                                </span>
                                            </td>
                                            <td className="py-2 text-right text-text-primary">
                                                {formatRupiah(order.total)}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        )}
                        <Pagination
                            links={orders.links}
                            lastPage={orders.last_page}
                            className="mt-4"
                        />
                    </section>
                </div>

                {/* Riwayat poin */}
                <section className="rounded-xl border border-border-subtle bg-surface p-5">
                    <p className="text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase">
                        Riwayat Poin
                    </p>
                    {points.data.length === 0 ? (
                        <p className="mt-4 text-sm text-text-muted">
                            Belum ada transaksi poin.
                        </p>
                    ) : (
                        <table className="mt-3 w-full text-left text-sm">
                            <tbody className="divide-y divide-border-subtle">
                                {points.data.map((tx) => (
                                    <tr key={tx.id}>
                                        <td className="py-2">
                                            <span className="text-text-primary">
                                                {tx.type_label}
                                            </span>
                                            {tx.note && (
                                                <span className="block text-xs text-text-muted">
                                                    {tx.note}
                                                </span>
                                            )}
                                            <span className="block text-xs text-text-muted">
                                                {formatDate(tx.created_at)}
                                            </span>
                                        </td>
                                        <td
                                            className={`py-2 text-right font-medium ${
                                                tx.points >= 0
                                                    ? 'text-green-700'
                                                    : 'text-red-600'
                                            }`}
                                        >
                                            {tx.points >= 0 ? '+' : ''}
                                            {tx.points}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                    <Pagination
                        links={points.links}
                        lastPage={points.last_page}
                        className="mt-4"
                    />
                </section>
            </div>
        </>
    );
}

AdminMemberShow.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Member', href: membersRoute() },
    ],
};
