import { Head, Link, usePage } from '@inertiajs/react';
import {
    create,
    show,
} from '@/actions/App/Http/Controllers/Admin/VoucherController';
import { Button } from '@/components/ui/button';
import { BatchStatusBadge, formatExpiry } from '@/components/voucher-batch';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as vouchersRoute } from '@/routes/admin/vouchers';
import type { AdminVouchersIndexProps, SharedFlash } from '@/types/admin';

export default function AdminVouchersIndex() {
    const { batches, flash } = usePage<AdminVouchersIndexProps & SharedFlash>()
        .props;

    return (
        <>
            <Head title="Voucher" />

            <div className="flex flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h1 className="font-display text-2xl font-medium text-navy">
                            Voucher
                        </h1>
                        <p className="mt-1 text-sm text-text-muted">
                            Kode potongan sekali pakai yang dimasukkan pembeli
                            saat checkout. Kode dikelompokkan per batch yang
                            berbagi nominal, minimal belanja, dan masa berlaku.
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={create().url}>+ Batch Baru</Link>
                    </Button>
                </div>

                {flash?.success && (
                    <p className="border border-navy bg-navy/5 px-4 py-2 text-sm text-navy">
                        {flash.success}
                    </p>
                )}

                <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Batch</th>
                                <th className="px-4 py-3 text-right">
                                    Potongan
                                </th>
                                <th className="px-4 py-3 text-right">
                                    Min. Belanja
                                </th>
                                <th className="px-4 py-3">Berlaku s.d.</th>
                                <th className="px-4 py-3 text-right">
                                    Terpakai
                                </th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {batches.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada voucher.
                                    </td>
                                </tr>
                            ) : (
                                batches.map((batch) => (
                                    <tr
                                        key={batch.id}
                                        className="hover:bg-surface-muted"
                                    >
                                        <td className="px-4 py-3 font-medium text-text-primary">
                                            {batch.name}
                                        </td>
                                        <td className="px-4 py-3 text-right text-text-primary">
                                            {formatRupiah(batch.amount)}
                                        </td>
                                        <td className="px-4 py-3 text-right text-text-muted">
                                            {batch.min_purchase > 0
                                                ? formatRupiah(
                                                      batch.min_purchase,
                                                  )
                                                : 'Tanpa minimal'}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {formatExpiry(batch.expires_on)}
                                        </td>
                                        <td className="px-4 py-3 text-right text-text-primary">
                                            {batch.used_count} /{' '}
                                            {batch.total_count}
                                        </td>
                                        <td className="px-4 py-3">
                                            <BatchStatusBadge batch={batch} />
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <Link
                                                href={show(batch.id).url}
                                                className="text-[12px] font-medium tracking-[0.1em] text-navy uppercase hover:underline"
                                            >
                                                Kelola
                                            </Link>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </div>
        </>
    );
}

AdminVouchersIndex.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Voucher', href: vouchersRoute() },
    ],
};
