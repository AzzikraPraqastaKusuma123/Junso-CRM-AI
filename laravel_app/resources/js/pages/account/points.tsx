import { Head, usePage } from '@inertiajs/react';
import AccountNav from '@/components/account/account-nav';
import { Pagination } from '@/components/pagination';
import SectionHeader from '@/components/store/section-header';
import type { AccountPointsProps } from '@/types/account';

const container = 'mx-auto w-full max-w-4xl px-4 md:px-6';

function formatDate(value: string | null): string {
    return value
        ? new Date(value).toLocaleDateString('id-ID', { dateStyle: 'medium' })
        : '—';
}

export default function AccountPoints() {
    const { balance, transactions } = usePage<AccountPointsProps>().props;

    return (
        <>
            <Head title="Poin Saya" />

            <section className={`${container} py-12 md:py-16`}>
                <SectionHeader eyebrow="Akun" title="Poin Junso Club" />
                <div className="mt-8">
                    <AccountNav />
                </div>

                <div className="mt-8 bg-navy px-6 py-8 text-white">
                    <p className="text-[11px] font-medium tracking-[0.18em] text-white/70 uppercase">
                        Saldo Poin
                    </p>
                    <p className="mt-2 font-display text-5xl font-medium">
                        {balance}
                    </p>
                </div>

                <p className="mt-8 text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                    Riwayat Poin
                </p>
                {transactions.data.length === 0 ? (
                    <p className="mt-4 text-sm text-text-muted">
                        Belum ada transaksi poin. Poin diperoleh otomatis setiap
                        pesanan selesai.
                    </p>
                ) : (
                    <div className="mt-3 divide-y divide-border-subtle border-y border-border-subtle">
                        {transactions.data.map((tx) => (
                            <div
                                key={tx.id}
                                className="flex items-center justify-between gap-3 py-3 text-sm"
                            >
                                <div>
                                    <p className="text-text-primary">
                                        {tx.type_label}
                                    </p>
                                    {tx.note && (
                                        <p className="text-xs text-text-muted">
                                            {tx.note}
                                        </p>
                                    )}
                                    <p className="text-xs text-text-muted">
                                        {formatDate(tx.created_at)}
                                    </p>
                                </div>
                                <span
                                    className={`font-medium ${
                                        tx.points >= 0
                                            ? 'text-green-700'
                                            : 'text-red-600'
                                    }`}
                                >
                                    {tx.points >= 0 ? '+' : ''}
                                    {tx.points}
                                </span>
                            </div>
                        ))}
                    </div>
                )}

                <Pagination
                    links={transactions.links}
                    lastPage={transactions.last_page}
                    className="mt-6"
                />
            </section>
        </>
    );
}
