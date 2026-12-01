import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { exportMethod } from '@/actions/App/Http/Controllers/Admin/ReportController';
import { Button } from '@/components/ui/button';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as reportsRoute } from '@/routes/admin/reports';
import type { AdminReportsProps } from '@/types/admin';

const field =
    'mt-1 border border-border-subtle bg-surface px-3 py-2 text-sm text-text-primary outline-none focus:border-navy';
const labelClass =
    'text-[11px] font-medium tracking-[0.14em] text-text-muted uppercase';

export default function AdminReports() {
    const { filters, summary, best_sellers } =
        usePage<AdminReportsProps>().props;

    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);

    const apply = () => {
        router.get(
            reportsRoute().url,
            { from, to },
            { preserveState: true, preserveScroll: true },
        );
    };

    const exportUrl = exportMethod({ query: { from, to } }).url;

    return (
        <>
            <Head title="Laporan" />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <h1 className="font-display text-2xl font-medium text-navy">
                    Laporan Penjualan
                </h1>

                {/* Filter rentang */}
                <div className="flex flex-wrap items-end gap-3 rounded-xl border border-border-subtle bg-surface p-4">
                    <div className="flex flex-col">
                        <label className={labelClass}>Dari</label>
                        <input
                            type="date"
                            value={from}
                            onChange={(e) => setFrom(e.target.value)}
                            className={field}
                        />
                    </div>
                    <div className="flex flex-col">
                        <label className={labelClass}>Sampai</label>
                        <input
                            type="date"
                            value={to}
                            onChange={(e) => setTo(e.target.value)}
                            className={field}
                        />
                    </div>
                    <Button onClick={apply}>Terapkan</Button>
                    <Button variant="outline" asChild>
                        <a href={exportUrl}>Export CSV</a>
                    </Button>
                </div>

                {/* Ringkasan */}
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="rounded-xl border border-border-subtle bg-surface p-5">
                        <p className={labelClass}>Total Pesanan (dibayar)</p>
                        <p className="mt-2 text-2xl font-semibold text-navy">
                            {summary.orders_count}
                        </p>
                    </div>
                    <div className="rounded-xl border border-border-subtle bg-surface p-5">
                        <p className={labelClass}>Omzet</p>
                        <p className="mt-2 text-2xl font-semibold text-navy">
                            {formatRupiah(summary.revenue)}
                        </p>
                    </div>
                </div>

                {/* Produk terlaris */}
                <div className="rounded-xl border border-border-subtle bg-surface p-5">
                    <p className={labelClass}>Produk Terlaris</p>
                    {best_sellers.length === 0 ? (
                        <p className="mt-4 text-sm text-text-muted">
                            Tidak ada penjualan pada rentang ini.
                        </p>
                    ) : (
                        <table className="mt-3 w-full text-left text-sm">
                            <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                                <tr>
                                    <th className="py-2">Produk</th>
                                    <th className="py-2 text-right">Terjual</th>
                                    <th className="py-2 text-right">Omzet</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {best_sellers.map((row) => (
                                    <tr key={row.product_name}>
                                        <td className="py-2 text-text-primary">
                                            {row.product_name}
                                        </td>
                                        <td className="py-2 text-right text-text-primary">
                                            {row.qty}
                                        </td>
                                        <td className="py-2 text-right text-text-primary">
                                            {formatRupiah(row.revenue)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>
            </div>
        </>
    );
}

AdminReports.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Laporan', href: reportsRoute() },
    ],
};
