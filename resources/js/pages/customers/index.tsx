import { Head, Link, router, usePage } from '@inertiajs/react';
import { RefreshCw, Search } from 'lucide-react';
import { useState } from 'react';
import { PageHeader, Pagination } from '@/components/ui';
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
    customerSummary?: {
        total_customers: number;
        web_customers: number;
        active_members: number;
        points_total: number;
        source_url: string;
        last_synced_at: string | null;
    };
    filters: { segment: string; search: string };
    segments: Array<{ value: string; label: string; count: number }>;
};

export default function CustomersIndex() {
    const { auth, customers, customerSummary, filters, segments } =
        usePage<CustomersProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const [search, setSearch] = useState(filters.search);
    const [recalculating, setRecalculating] = useState(false);

    const handleRecalculateRfm = () => {
        router.post(
            '/customers/recalculate-rfm',
            {},
            {
                preserveScroll: true,
                onStart: () => setRecalculating(true),
                onFinish: () => setRecalculating(false),
            },
        );
    };

    const navigate = (patch: Partial<CustomersProps['filters']>) => {
        router.get(
            '/customers',
            { ...filters, ...patch },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title="Data Pelanggan" />

            <div className="space-y-3.5">
                <PageHeader
                    title="Data Pelanggan"
                    actions={
                        <button
                            type="button"
                            disabled={recalculating}
                            onClick={handleRecalculateRfm}
                            className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            <RefreshCw
                                className={`h-3.5 w-3.5 ${recalculating ? 'animate-spin' : ''}`}
                            />
                            {recalculating
                                ? 'Menghitung...'
                                : 'Perbarui Grup'}
                        </button>
                    }
                />

                {customerSummary && (
                    <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Total Pelanggan CRM
                            </p>
                            <p className="tabular-nums mt-1 text-xl font-extrabold text-text-primary">
                                {customerSummary.total_customers} akun
                            </p>
                        </div>
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Akun Website junso.id
                            </p>
                            <p className="tabular-nums mt-1 text-xl font-extrabold text-navy">
                                {customerSummary.web_customers} tersinkron
                            </p>
                        </div>
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Member Skin Club Aktif
                            </p>
                            <p className="tabular-nums mt-1 text-xl font-extrabold text-emerald-700">
                                {customerSummary.active_members} member
                            </p>
                        </div>
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Total Poin Pelanggan
                            </p>
                            <p className="tabular-nums mt-1 text-xl font-extrabold text-text-primary">
                                {customerSummary.points_total.toLocaleString(
                                    'id-ID',
                                )}{' '}
                                poin
                            </p>
                        </div>
                    </div>
                )}

                <div className="flex flex-col gap-2.5 rounded-2xl border border-border-subtle bg-surface p-3 shadow-[0_1px_3px_rgba(17,24,39,0.03)] sm:flex-row sm:items-center sm:justify-between">
                    <div className="no-scrollbar scroll-fade -mx-1 flex flex-nowrap gap-1.5 overflow-x-auto px-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 sm:[mask-image:none]">
                        <button
                            type="button"
                            onClick={() => navigate({ segment: 'all' })}
                            className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                filters.segment === 'all'
                                    ? 'border-navy bg-navy text-white'
                                    : 'border-border-subtle bg-surface-muted/50 text-text-muted hover:border-navy hover:text-text-primary'
                            }`}
                        >
                            Semua Kelompok
                        </button>
                        {segments.map((seg) => (
                            <button
                                key={seg.value}
                                type="button"
                                onClick={() => navigate({ segment: seg.value })}
                                className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                    filters.segment === seg.value
                                        ? 'border-navy bg-navy text-white'
                                        : 'border-border-subtle bg-surface-muted/50 text-text-muted hover:border-navy hover:text-text-primary'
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
                        className="flex w-full gap-2 sm:w-auto"
                    >
                        <div className="relative flex-1 sm:w-60">
                            <Search className="absolute top-2.5 left-3 h-3.5 w-3.5 text-text-muted" />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari nama, no. WA, email..."
                                className="w-full rounded-xl border border-border-subtle py-1.5 pr-3 pl-8 text-xs outline-none focus:border-navy"
                            />
                        </div>
                        <button
                            type="submit"
                            className="rounded-xl border border-navy px-3.5 py-1.5 text-xs font-bold text-navy hover:bg-navy hover:text-white"
                        >
                            Cari
                        </button>
                    </form>
                </div>

                {/* Tabel Desktop */}
                <div className="hidden overflow-x-auto rounded-2xl border border-border-subtle bg-surface shadow-[0_1px_3px_rgba(17,24,39,0.03)] md:block">
                    <table className="w-full text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted/70 text-[11px] font-semibold text-text-muted">
                            <tr>
                                <th className="px-4 py-3">Pembeli</th>
                                <th className="px-4 py-3">Kelompok</th>
                                <th className="px-4 py-3">
                                    Member VIP
                                </th>
                                <th className="px-4 py-3 text-right">
                                    Pesanan
                                </th>
                                <th className="px-4 py-3 text-right">
                                    {canViewReports
                                        ? 'Total Belanja'
                                        : 'Status Data'}
                                </th>
                                <th className="px-4 py-3">Belanja Terakhir</th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {customers.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="px-4 py-8 text-center text-text-muted"
                                    >
                                        Belum ada data pelanggan yang cocok.
                                    </td>
                                </tr>
                            ) : (
                                customers.data.map((c) => (
                                    <tr
                                        key={c.id}
                                        className="hover:bg-surface-muted/40"
                                    >
                                        <td className="px-4 py-3">
                                            <Link
                                                href={`/customers/${c.id}`}
                                                className="font-bold text-navy hover:underline"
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
                                                className={`inline-block rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${rfmBadgeClass(c.rfm_segment)}`}
                                            >
                                                {c.rfm_label}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3">
                                            {c.member_no ? (
                                                <div>
                                                    <span className="font-mono font-semibold text-navy">
                                                        {c.member_no}
                                                    </span>
                                                    <span className="ml-1.5 text-[10px] text-text-muted uppercase">
                                                        ({c.membership_status})
                                                    </span>
                                                </div>
                                            ) : (
                                                <span className="text-text-muted">
                                                    Pembeli Reguler
                                                </span>
                                            )}
                                            {c.skin_type && (
                                                <p className="text-[11px] text-text-muted">
                                                    Kulit: {c.skin_type} ·{' '}
                                                    {c.points_balance} poin
                                                </p>
                                            )}
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right font-semibold">
                                            {c.orders_count}x
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right font-bold text-text-primary">
                                            {canViewReports &&
                                            c.total_spent !== null
                                                ? formatRupiah(c.total_spent)
                                                : 'Tersedia untuk Owner'}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {formatDateTime(c.last_order_at)}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <Link
                                                href={`/customers/${c.id}`}
                                                className="inline-flex rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                            >
                                                Lihat Profil
                                            </Link>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Kartu Mobile (< md) */}
                <div className="space-y-3 md:hidden">
                    {customers.data.map((c) => (
                        <div
                            key={c.id}
                            className="rounded-2xl border border-border-subtle bg-surface p-4"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <Link
                                        href={`/customers/${c.id}`}
                                        className="text-sm font-bold text-navy hover:underline"
                                    >
                                        {c.name}
                                    </Link>
                                    <p className="text-[11px] text-text-muted">
                                        {c.phone_normalized || '—'} ·{' '}
                                        {c.city || '—'}
                                    </p>
                                </div>
                                <span
                                    className={`rounded-md border px-2 py-0.5 text-[10px] font-bold uppercase ${rfmBadgeClass(c.rfm_segment)}`}
                                >
                                    {c.rfm_label}
                                </span>
                            </div>
                            <div className="mt-2 flex items-center justify-between text-xs">
                                <span className="text-text-muted">
                                    {c.orders_count} pesanan
                                </span>
                                <Link
                                    href={`/customers/${c.id}`}
                                    className="font-bold text-navy hover:underline"
                                >
                                    Lihat Profil →
                                </Link>
                            </div>
                        </div>
                    ))}
                </div>

                <Pagination
                    links={customers.links}
                    lastPage={customers.last_page}
                />
            </div>
        </>
    );
}
