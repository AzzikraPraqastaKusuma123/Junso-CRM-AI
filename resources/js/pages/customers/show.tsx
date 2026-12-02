import { Head, Link, usePage } from '@inertiajs/react';
import { Check, Copy, Sparkles } from 'lucide-react';
import { useState } from 'react';
import { PageHeader, SectionCard } from '@/components/ui';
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
                    `${data.summary}\n\nLangkah disarankan: ${data.next_best_action}`,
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

            <div className="space-y-5">
                <PageHeader
                    backHref="/customers"
                    backLabel="Kembali ke Daftar Pelanggan"
                    title={customer.name}
                    description="Lihat profil lengkap, riwayat transaksi, dan buat contoh pesan sapaan WhatsApp agar pembeli kembali belanja."
                    actions={
                        <>
                            <span
                                className={`rounded-lg border px-2.5 py-1 text-[11px] font-bold uppercase ${rfmBadgeClass(customer.rfm_segment)}`}
                            >
                                {customer.rfm_label}
                            </span>
                            <button
                                type="button"
                                onClick={runAiInsight}
                                disabled={loading}
                                className="inline-flex items-center gap-1.5 rounded-xl bg-navy px-4 py-2 text-xs font-bold text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <Sparkles className="h-3.5 w-3.5" />
                                {loading
                                    ? 'Menyusun...'
                                    : 'Buat Saran & Draf Sapaan WA'}
                            </button>
                        </>
                    }
                />

                {/* Saran & Contoh Sapaan WhatsApp — tenang & mudah dibaca */}
                {(insight || notes) && (
                    <section className="rounded-2xl border border-border-subtle border-l-4 border-l-navy bg-surface p-5 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <span className="inline-flex items-center gap-1.5 rounded-md bg-indigo-50 px-2.5 py-1 text-xs font-bold text-navy">
                                <Sparkles className="h-3.5 w-3.5" />
                                Saran Pendekatan Pelanggan
                                {insight ? ` (${insight.provider})` : ''}
                            </span>
                        </div>

                        {insight ? (
                            <div className="grid gap-5 lg:grid-cols-2">
                                <div className="space-y-3 text-xs">
                                    <div>
                                        <p className="font-bold text-text-primary">
                                            Ringkasan Kondisi Pembeli
                                        </p>
                                        <p className="mt-1 leading-relaxed text-text-muted">
                                            {insight.summary}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="font-bold text-text-primary">
                                            Langkah yang Disarankan
                                        </p>
                                        <p className="mt-1 leading-relaxed text-text-muted">
                                            {insight.next_best_action}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="font-bold text-text-primary">
                                            Produk yang Cocok Ditawarkan
                                        </p>
                                        <div className="mt-1.5 flex flex-wrap gap-1.5">
                                            {insight.product_recommendations.map(
                                                (rec, i) => (
                                                    <span
                                                        key={i}
                                                        className="rounded-lg border border-indigo-200 bg-indigo-50/70 px-2.5 py-1 text-[11px] font-semibold text-navy"
                                                    >
                                                        {rec}
                                                    </span>
                                                ),
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="rounded-xl border border-border-subtle bg-surface-muted/60 p-4">
                                    <div className="mb-2 flex items-center justify-between">
                                        <span className="text-xs font-bold text-text-primary">
                                            Contoh Pesan WhatsApp Siap Kirim
                                        </span>
                                        <button
                                            type="button"
                                            onClick={copyWhatsapp}
                                            className="inline-flex items-center gap-1 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-navy hover:border-navy"
                                        >
                                            {copied ? (
                                                <>
                                                    <Check className="h-3 w-3" />
                                                    Tersalin
                                                </>
                                            ) : (
                                                <>
                                                    <Copy className="h-3 w-3" />
                                                    Salin Teks
                                                </>
                                            )}
                                        </button>
                                    </div>
                                    <pre className="whitespace-pre-wrap font-sans text-xs leading-relaxed text-text-primary">
                                        {insight.whatsapp_script}
                                    </pre>
                                </div>
                            </div>
                        ) : (
                            <pre className="whitespace-pre-wrap font-sans text-xs leading-relaxed text-text-primary">
                                {notes}
                            </pre>
                        )}
                    </section>
                )}

                <div className="grid gap-5 lg:grid-cols-3">
                    <div className="space-y-5">
                        <SectionCard title="Kontak & Riwayat Belanja">
                            <dl className="space-y-3 text-xs">
                                <div>
                                    <dt className="text-text-muted">
                                        No. WhatsApp
                                    </dt>
                                    <dd className="font-mono font-semibold text-text-primary">
                                        {customer.phone_normalized || '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Email</dt>
                                    <dd>{customer.email || '—'}</dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Kota / Provinsi
                                    </dt>
                                    <dd>
                                        {[customer.city, customer.province]
                                            .filter(Boolean)
                                            .join(', ') || '—'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Jumlah Order &amp; Nilai Belanja
                                    </dt>
                                    <dd className="font-bold text-navy">
                                        {customer.orders_count}x pesanan
                                        {canViewReports &&
                                        customer.total_spent !== null
                                            ? ` · ${formatRupiah(customer.total_spent)}`
                                            : ''}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Terakhir Belanja
                                    </dt>
                                    <dd>
                                        {formatDateTime(customer.last_order_at)}
                                    </dd>
                                </div>
                            </dl>
                        </SectionCard>

                        <SectionCard title="Profil Kulit & Member VIP">
                            <dl className="space-y-3 text-xs">
                                <div>
                                    <dt className="text-text-muted">
                                        Nomor Member VIP
                                    </dt>
                                    <dd className="font-mono font-bold text-navy">
                                        {customer.member_no ||
                                            'Belum terdaftar VIP'}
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
                                    <dt className="text-text-muted">
                                        Produk yang Diminati
                                    </dt>
                                    <dd>{customer.interest || '—'}</dd>
                                </div>
                            </dl>
                        </SectionCard>
                    </div>

                    <SectionCard
                        title="Riwayat Pesanan Pembeli Ini"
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
                                                    className="font-mono text-xs font-bold text-navy hover:underline"
                                                >
                                                    {order.order_number}
                                                </Link>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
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
                                            <p className="tabular-nums text-xs font-bold text-text-primary">
                                                {canViewReports &&
                                                order.gross_amount !== null
                                                    ? formatRupiah(
                                                          order.gross_amount,
                                                      )
                                                    : 'Mode Staf'}
                                            </p>
                                            <span
                                                className={`mt-1 inline-block rounded border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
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
