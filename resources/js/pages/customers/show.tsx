import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Check, Copy, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { SectionCard } from '@/components/ui';
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
    rfmBadgeClass,
    statusBadgeClass,
} from '@/lib/format';
import type { CustomerInsight, SharedProps } from '@/types';

type CustomerShowProps = SharedProps & {
    customer: {
        id: number;
        junso_user_id: number | null;
        name: string;
        email: string | null;
        phone_normalized: string | null;
        city: string | null;
        province: string | null;
        skin_type: string | null;
        goals: string[];
        interest: string | null;
        member_no: string | null;
        membership_status: string | null;
        points_balance: number;
        orders_count: number;
        total_spent: number | null;
        last_order_at: string | null;
        rfm_segment: string;
        rfm_label: string;
        ai_notes: string | null;
    };
    orders: Array<{
        id: number;
        order_number: string;
        channel_code: string | null;
        channel_name: string | null;
        status_unified: string;
        status_label: string;
        gross_amount: number | null;
        ordered_at: string;
        items_summary: string;
    }>;
};

export default function CustomerShow() {
    const { auth, customer, orders } = usePage<CustomerShowProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const [insight, setInsight] = useState<CustomerInsight | null>(null);
    const [loading, setLoading] = useState(false);
    const [copied, setCopied] = useState(false);
    const [notes, setNotes] = useState(customer.ai_notes);

    const runAiInsight = async () => {
        setLoading(true);
        try {
            const token =
                document
                    .querySelector('meta[name="csrf-token"]')
                    ?.getAttribute('content') ?? '';
            const res = await fetch(`/customers/${customer.id}/ai-insight`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (res.ok) {
                const data = (await res.json()) as CustomerInsight;
                setInsight(data);
                setNotes(
                    `${data.summary}\n\nAksi Disarankan: ${data.next_best_action}`,
                );
            }
        } finally {
            setLoading(false);
        }
    };

    const copyWhatsapp = async () => {
        if (!insight) return;
        await navigator.clipboard.writeText(insight.whatsapp_script);
        setCopied(true);
        setTimeout(() => setCopied(false), 2000);
    };

    return (
        <>
            <Head title={`Profil ${customer.name}`} />

            <div className="space-y-6">
                <div>
                    <Link
                        href="/customers"
                        className="inline-flex items-center gap-1.5 text-xs text-text-muted hover:text-navy"
                    >
                        <ArrowLeft className="h-3.5 w-3.5" />
                        Kembali ke daftar pelanggan
                    </Link>

                    <div className="mt-2 flex flex-wrap items-center justify-between gap-4">
                        <div className="flex flex-wrap items-center gap-3">
                            <h1 className="font-display text-3xl font-medium text-navy">
                                {customer.name}
                            </h1>
                            <span
                                className={`border px-2.5 py-0.5 text-[10px] font-semibold uppercase ${rfmBadgeClass(customer.rfm_segment)}`}
                            >
                                {customer.rfm_label}
                            </span>
                        </div>

                        <button
                            type="button"
                            onClick={runAiInsight}
                            disabled={loading}
                            className="inline-flex items-center gap-2 bg-navy px-4 py-2.5 text-xs font-medium tracking-[0.12em] text-white uppercase hover:bg-navy-hover disabled:opacity-60"
                        >
                            <Sparkles className="h-4 w-4" />
                            {loading
                                ? 'Menganalisis...'
                                : 'Generate AI Insight & Skrip WA'}
                        </button>
                    </div>
                </div>

                {/* AI Recommendation Box */}
                {(insight || notes) && (
                    <section className="border border-navy/25 bg-navy p-5 text-white">
                        <div className="mb-3 flex items-center justify-between">
                            <span className="inline-flex items-center gap-2 text-[11px] font-semibold tracking-[0.16em] uppercase">
                                <Sparkles className="h-4 w-4" />
                                AI Customer Strategy
                                {insight
                                    ? ` (${insight.provider} · ${insight.model})`
                                    : ''}
                            </span>
                        </div>

                        {insight ? (
                            <div className="grid gap-5 lg:grid-cols-2">
                                <div className="space-y-3 text-xs">
                                    <div>
                                        <p className="text-[10px] tracking-[0.14em] text-white/60 uppercase">
                                            Ringkasan Profil
                                        </p>
                                        <p className="mt-1 leading-relaxed text-white/95">
                                            {insight.summary}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] tracking-[0.14em] text-white/60 uppercase">
                                            Next Best Action
                                        </p>
                                        <p className="mt-1 leading-relaxed text-white/95">
                                            {insight.next_best_action}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] tracking-[0.14em] text-white/60 uppercase">
                                            Rekomendasi Produk
                                        </p>
                                        <div className="mt-1.5 flex flex-wrap gap-1.5">
                                            {insight.product_recommendations.map(
                                                (rec, i) => (
                                                    <span
                                                        key={i}
                                                        className="border border-white/25 bg-white/10 px-2.5 py-1 text-[11px]"
                                                    >
                                                        {rec}
                                                    </span>
                                                ),
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="border border-white/20 bg-white/5 p-4">
                                    <div className="mb-2 flex items-center justify-between">
                                        <span className="text-[10px] tracking-[0.14em] text-white/70 uppercase">
                                            Draf Follow-up WhatsApp
                                        </span>
                                        <button
                                            type="button"
                                            onClick={copyWhatsapp}
                                            className="inline-flex items-center gap-1 border border-white/30 px-2.5 py-1 text-[10px] uppercase hover:bg-white/10"
                                        >
                                            {copied ? (
                                                <>
                                                    <Check className="h-3 w-3" />
                                                    Tersalin
                                                </>
                                            ) : (
                                                <>
                                                    <Copy className="h-3 w-3" />
                                                    Salin Pesan
                                                </>
                                            )}
                                        </button>
                                    </div>
                                    <pre className="whitespace-pre-wrap font-sans text-xs leading-relaxed text-white/95">
                                        {insight.whatsapp_script}
                                    </pre>
                                </div>
                            </div>
                        ) : (
                            <pre className="whitespace-pre-wrap font-sans text-xs leading-relaxed text-white/90">
                                {notes}
                            </pre>
                        )}
                    </section>
                )}

                <div className="grid gap-6 lg:grid-cols-3">
                    <div className="space-y-6">
                        <SectionCard title="Kontak & Metrik Belanja">
                            <dl className="space-y-2.5 text-xs">
                                <div>
                                    <dt className="text-text-muted">WhatsApp</dt>
                                    <dd className="font-mono font-medium">
                                        {customer.phone_normalized || '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Email</dt>
                                    <dd>{customer.email || '—'}</dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Lokasi</dt>
                                    <dd>
                                        {[customer.city, customer.province]
                                            .filter(Boolean)
                                            .join(', ') || '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Total Pesanan & Belanja
                                    </dt>
                                    <dd className="font-semibold text-navy">
                                        {customer.orders_count}x
                                        {canViewReports &&
                                        customer.total_spent !== null
                                            ? ` · ${formatRupiah(customer.total_spent)}`
                                            : ''}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Pesanan Terakhir
                                    </dt>
                                    <dd>
                                        {formatDateTime(customer.last_order_at)}
                                    </dd>
                                </div>
                            </dl>
                        </SectionCard>

                        <SectionCard title="Profil Kulit & Skin Club">
                            <dl className="space-y-2.5 text-xs">
                                <div>
                                    <dt className="text-text-muted">
                                        No. Member VIP
                                    </dt>
                                    <dd className="font-mono font-semibold text-navy">
                                        {customer.member_no || 'Belum VIP'}
                                        {customer.membership_status
                                            ? ` (${customer.membership_status})`
                                            : ''}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Saldo Poin
                                    </dt>
                                    <dd className="font-semibold">
                                        {customer.points_balance} poin
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Tipe Kulit
                                    </dt>
                                    <dd>{customer.skin_type || '—'}</dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Target Perawatan
                                    </dt>
                                    <dd>
                                        {customer.goals.length > 0
                                            ? customer.goals.join(', ')
                                            : '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Minat</dt>
                                    <dd>{customer.interest || '—'}</dd>
                                </div>
                            </dl>
                        </SectionCard>
                    </div>

                    <SectionCard
                        title="Riwayat Pesanan Lintas Kanal"
                        className="lg:col-span-2"
                    >
                        {orders.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Belum ada riwayat transaksi.
                            </p>
                        ) : (
                            <div className="divide-y divide-border-subtle">
                                {orders.map((order) => (
                                    <div
                                        key={order.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-3"
                                    >
                                        <div className="min-w-0">
                                            <div className="flex items-center gap-2">
                                                <Link
                                                    href={`/orders/${order.id}`}
                                                    className="font-mono text-xs font-semibold text-navy hover:underline"
                                                >
                                                    {order.order_number}
                                                </Link>
                                                <span
                                                    className={`border px-1.5 py-0.5 text-[9px] font-medium uppercase ${channelBadgeClass(order.channel_code)}`}
                                                >
                                                    {order.channel_name}
                                                </span>
                                            </div>
                                            <p className="mt-1 text-xs text-text-muted">
                                                {order.items_summary || '—'}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {formatDateTime(
                                                    order.ordered_at,
                                                )}
                                            </p>
                                        </div>
                                        <div className="text-right">
                                            <p className="text-xs font-semibold text-navy">
                                                {canViewReports &&
                                                order.gross_amount !== null
                                                    ? formatRupiah(
                                                          order.gross_amount,
                                                      )
                                                    : 'Operasional'}
                                            </p>
                                            <span
                                                className={`mt-1 inline-block border px-1.5 py-0.5 text-[9px] font-medium uppercase ${statusBadgeClass(order.status_unified)}`}
                                            >
                                                {order.status_label}
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>
            </div>
        </>
    );
}
