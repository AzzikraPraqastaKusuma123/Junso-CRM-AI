import { Head, Link, router, usePage } from '@inertiajs/react';
import { RefreshCw, Search } from 'lucide-react';
import { useState } from 'react';
import { Pagination } from '@/components/ui';
import {
    formatDateTime,
    formatRupiah,
    rfmBadgeClass,
} from '@/lib/format';
import type { Paginated, SharedProps } from '@/types';

type CustomerRow = {
    id: number;
    name: string;
    email: string | null;
    phone_normalized: string | null;
    city: string | null;
    skin_type: string | null;
    member_no: string | null;
    membership_status: string | null;
    points_balance: number;
    orders_count: number;
    total_spent: number | null;
    last_order_at: string | null;
    rfm_segment: string;
    rfm_label: string;
};

type CustomersProps = SharedProps & {
    customers: Paginated<CustomerRow>;
    filters: { segment: string; search: string };
    segments: Array<{ value: string; label: string; count: number }>;
};

export default function CustomersIndex() {
    const { auth, customers, filters, segments } =
        usePage<CustomersProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const [search, setSearch] = useState(filters.search);

    const navigate = (patch: Partial<CustomersProps['filters']>) => {
        router.get(
            '/customers',
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Pelanggan & Segmentasi RFM" />

            <div className="space-y-5">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <p className="text-[11px] font-medium tracking-[0.2em] text-text-muted uppercase">
                            CRM 360° & RFM Engine
                        </p>
                        <h1 className="font-display text-3xl font-medium text-navy">
                            Pelanggan Lintas Kanal
                        </h1>
                    </div>

                    <button
                        type="button"
                        onClick={() =>
                            router.post('/customers/recalculate-rfm')
                        }
                        className="inline-flex items-center gap-2 bg-navy px-4 py-2.5 text-[11px] font-medium tracking-[0.14em] text-white uppercase hover:bg-navy-hover"
                    >
                        <RefreshCw className="h-3.5 w-3.5" />
                        Hitung Ulang RFM
                    </button>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3 border border-border-subtle bg-surface p-3">
                    <div className="flex flex-wrap gap-1.5">
                        <button
                            type="button"
                            onClick={() => navigate({ segment: 'all' })}
                            className={`border px-3 py-1.5 text-xs font-medium ${
                                filters.segment === 'all'
                                    ? 'border-navy bg-navy text-white'
                                    : 'border-border-subtle text-text-muted hover:border-navy'
                            }`}
                        >
                            Semua Segmen
                        </button>
                        {segments.map((seg) => (
                            <button
                                key={seg.value}
                                type="button"
                                onClick={() => navigate({ segment: seg.value })}
                                className={`border px-3 py-1.5 text-xs font-medium ${
                                    filters.segment === seg.value
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle text-text-muted hover:border-navy'
                                }`}
                            >
                                {seg.label} ({seg.count})
                            </button>
                        ))}
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            navigate({ search });
                        }}
                        className="flex gap-2"
                    >
                        <div className="relative">
                            <Search className="absolute top-2.5 left-2.5 h-3.5 w-3.5 text-text-muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Nama, email, WA, no. member..."
                                className="border border-border-subtle py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <button
                            type="submit"
                            className="border border-navy px-3 py-1.5 text-xs font-medium text-navy uppercase hover:bg-navy hover:text-white"
                        >
                            Cari
                        </button>
                    </form>
                </div>

                <div className="overflow-x-auto border border-border-subtle bg-surface">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted text-[10px] tracking-[0.12em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Pelanggan</th>
                                <th className="px-4 py-3">Segmen RFM</th>
                                <th className="px-4 py-3">Skin Club & Kulit</th>
                                <th className="px-4 py-3 text-right">Order</th>
                                <th className="px-4 py-3 text-right">
                                    Total Belanja
                                </th>
                                <th className="px-4 py-3">Order Terakhir</th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {customers.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada data pelanggan.
                                    </td>
                                </tr>
                            ) : (
                                customers.data.map((c) => (
                                    <tr
                                        key={c.id}
                                        className="hover:bg-surface-muted/50"
                                    >
                                        <td className="px-4 py-3">
                                            <Link
                                                href={`/customers/${c.id}`}
                                                className="font-semibold text-navy hover:underline"
                                            >
                                                {c.name}
                                            </Link>
                                            <p className="text-[11px] text-text-muted">
                                                {c.phone_normalized || '—'} ·{' '}
                                                {c.email || 'Tanpa email'}
                                            </p>
                                            {c.city && (
                                                <p className="text-[10px] text-text-muted">
                                                    {c.city}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block border px-2 py-0.5 text-[10px] font-medium uppercase ${rfmBadgeClass(c.rfm_segment)}`}
                                            >
                                                {c.rfm_label}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3">
                                            {c.member_no ? (
                                                <div>
                                                    <span className="font-mono font-medium text-navy">
                                                        {c.member_no}
                                                    </span>
                                                    <span className="ml-1.5 text-[10px] text-text-muted uppercase">
                                                        ({c.membership_status})
                                                    </span>
                                                </div>
                                            ) : (
                                                <span className="text-text-muted">
                                                    Non-VIP
                                                </span>
                                            )}
                                            {c.skin_type && (
                                                <p className="text-[11px] text-text-muted">
                                                    Kulit: {c.skin_type} ·{' '}
                                                    {c.points_balance} poin
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-right font-medium">
                                            {c.orders_count}x
                                        </td>
                                        <td className="px-4 py-3 text-right font-semibold text-navy">
                                            {canViewReports &&
                                            c.total_spent !== null
                                                ? formatRupiah(c.total_spent)
                                                : '—'}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {formatDateTime(c.last_order_at)}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <Link
                                                href={`/customers/${c.id}`}
                                                className="border border-navy px-2.5 py-1 text-[10px] font-medium text-navy uppercase hover:bg-navy hover:text-white"
                                            >
                                                Profil & AI
                                            </Link>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination
                    links={customers.links}
                    lastPage={customers.last_page}
                />
            </div>
        </>
    );
}
