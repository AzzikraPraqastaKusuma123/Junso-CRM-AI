import { Head, Link, usePage } from "@inertiajs/react";
import { Check, Copy, MessageSquareText } from "lucide-react";
import { useState } from "react";
import { PageHeader, SectionCard } from "@/components/ui";
import {
    channelBadgeClass,
    formatDateTime,
    formatRupiah,
    rfmBadgeClass,
    statusBadgeClass,
} from "@/lib/format";
import { csrfHeaders } from "@/lib/instant-chat";
import type { CustomerInsight, SharedProps } from "@/types";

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
    const [aiError, setAiError] = useState<string | null>(null);
    const [copied, setCopied] = useState(false);
    const [notes, setNotes] = useState(customer.ai_notes);

    const runAiInsight = async () => {
        setLoading(true);
        setAiError(null);
        try {
            const res = await fetch(`/customers/${customer.id}/ai-insight`, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    ...csrfHeaders(),
                },
            });
            const data = (await res.json().catch(() => null)) as
                | (CustomerInsight & { message?: string })
                | null;
            if (!res.ok || !data) {
                setAiError(
                    data?.message ||
                        (res.status === 419
                            ? "Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi."
                            : `Gagal menyusun sapaan AI (HTTP ${res.status}).`),
                );
                return;
            }
            setInsight({
                ...data,
                product_recommendations: Array.isArray(
                    data.product_recommendations,
                )
                    ? data.product_recommendations
                    : [],
            });
            setNotes(
                `${data.summary}\n\nLangkah disarankan: ${data.next_best_action}`,
            );
        } catch {
            setAiError(
                "Tidak dapat terhubung ke server saat membuat sapaan WhatsApp.",
            );
        } finally {
            setLoading(false);
        }
    };

    const copyWhatsapp = async () => {
        if (!insight) return;
        try {
            await navigator.clipboard.writeText(insight.whatsapp_script);
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            setAiError("Gagal menyalin teks ke clipboard browser.");
        }
    };

    return (
        <>
            <Head title={`Profil ${customer.name}`} />

            <div className="space-y-4 sm:space-y-6">
                <PageHeader
                    backHref="/customers"
                    backLabel="Daftar Pelanggan"
                    title={customer.name}
                    actions={
                        <>
                            <span
                                className={`inline-flex h-9 items-center rounded-lg border px-2.5 text-[12px] font-medium ${rfmBadgeClass(customer.rfm_segment)}`}
                            >
                                {customer.rfm_label}
                            </span>
                            <button
                                type="button"
                                onClick={runAiInsight}
                                disabled={loading}
                                className="inline-flex h-11 items-center justify-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:h-9"
                            >
                                <MessageSquareText className="h-4 w-4" />
                                {loading ? "Memproses..." : "Buat Sapaan WA"}
                            </button>
                        </>
                    }
                />

                {aiError && (
                    <div
                        role="alert"
                        className="rounded-[10px] border border-danger/30 bg-rose-50 px-4 py-2.5 text-[12.5px] font-medium text-danger"
                    >
                        {aiError}
                    </div>
                )}

                {/* Saran dan contoh sapaan WhatsApp */}
                {(insight || notes) && (
                    <section className="rounded-[10px] border border-border-subtle border-l-4 border-l-navy bg-surface p-5 sm:p-6">
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <span className="inline-flex items-center gap-1.5 rounded-md bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-navy">
                                <MessageSquareText className="h-3.5 w-3.5" />
                                Saran Sapaan Pelanggan
                            </span>
                        </div>

                        {insight ? (
                            <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-2">
                                <div className="space-y-3 text-xs">
                                    <div>
                                        <p className="font-semibold text-text-primary">
                                            Ringkasan Kondisi Pembeli
                                        </p>
                                        <p className="mt-1 leading-relaxed text-text-muted">
                                            {insight.summary}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="font-semibold text-text-primary">
                                            Langkah yang Disarankan
                                        </p>
                                        <p className="mt-1 leading-relaxed text-text-muted">
                                            {insight.next_best_action}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="font-semibold text-text-primary">
                                            Produk yang Cocok Ditawarkan
                                        </p>
                                        <div className="mt-1.5 flex flex-wrap gap-1.5">
                                            {(Array.isArray(
                                                insight.product_recommendations,
                                            )
                                                ? insight.product_recommendations
                                                : []
                                            ).map((rec, i) => (
                                                <span
                                                    key={i}
                                                    className="rounded-lg border border-indigo-200 bg-indigo-50/70 px-2.5 py-1 text-[11px] font-semibold text-navy"
                                                >
                                                    {rec}
                                                </span>
                                            ))}
                                        </div>
                                    </div>
                                </div>

                                <div className="rounded-xl border border-border-subtle bg-surface-muted/60 p-4">
                                    <div className="mb-2 flex items-center justify-between">
                                        <span className="text-xs font-semibold text-text-primary">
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

                <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-3">
                    <div className="space-y-3.5">
                        <SectionCard title="Riwayat Belanja">
                            <dl className="space-y-3 text-xs">
                                <div>
                                    <dt className="text-text-muted">
                                        No. WhatsApp
                                    </dt>
                                    <dd className="font-mono font-semibold text-text-primary">
                                        {customer.phone_normalized || "—"}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">Email</dt>
                                    <dd className="break-all">
                                        {customer.email || "—"}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Kota / Provinsi
                                    </dt>
                                    <dd>
                                        {[customer.city, customer.province]
                                            .filter(Boolean)
                                            .join(", ") || "—"}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Total Belanja
                                    </dt>
                                    <dd className="font-semibold text-navy">
                                        {customer.orders_count}x pesanan
                                        {canViewReports &&
                                        customer.total_spent !== null
                                            ? ` · ${formatRupiah(customer.total_spent)}`
                                            : ""}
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

                        <SectionCard title="Profil Kulit">
                            <dl className="space-y-3 text-xs">
                                <div>
                                    <dt className="text-text-muted">
                                        Nomor Member VIP
                                    </dt>
                                    <dd className="font-mono font-semibold text-navy">
                                        {customer.member_no ||
                                            "Belum terdaftar VIP"}
                                        {customer.membership_status
                                            ? ` (${customer.membership_status})`
                                            : ""}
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
                                    <dd>{customer.skin_type || "—"}</dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Target Perawatan
                                    </dt>
                                    <dd>
                                        {customer.goals.length > 0
                                            ? customer.goals.join(", ")
                                            : "—"}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-text-muted">
                                        Produk yang Diminati
                                    </dt>
                                    <dd>{customer.interest || "—"}</dd>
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
                                                    className="font-mono text-xs font-semibold text-navy hover:underline"
                                                >
                                                    {order.order_number}
                                                </Link>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold ${channelBadgeClass(order.channel_code)}`}
                                                >
                                                    {order.channel_name}
                                                </span>
                                            </div>
                                            <p className="mt-1 text-xs text-text-muted">
                                                {order.items_summary || "—"}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                {formatDateTime(
                                                    order.ordered_at,
                                                )}
                                            </p>
                                        </div>
                                        <div className="sm:text-right">
                                            <p className="tabular-nums text-xs font-semibold text-text-primary">
                                                {canViewReports &&
                                                order.gross_amount !== null
                                                    ? formatRupiah(
                                                          order.gross_amount,
                                                      )
                                                    : "Mode Staf"}
                                            </p>
                                            <span
                                                className={`mt-1 inline-block rounded border px-1.5 py-0.5 text-[11px] font-semibold ${statusBadgeClass(order.status_unified)}`}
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
