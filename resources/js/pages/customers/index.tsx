import { Head, Link, router, usePage } from "@inertiajs/react";
import { MessageCircle, RefreshCw, Search, Sparkles } from "lucide-react";
import { useState } from "react";
import { InfoTip, PageHeader, Pagination, SectionCard } from "@/components/ui";
import { formatDateTime, formatRupiah, rfmBadgeClass } from "@/lib/format";
import type { Paginated, SharedProps } from "@/types";

type CustomerRow = {
    id: number;
    name: string;
    email: string | null;
    phone_normalized: string | null;
    wa_url?: string | null;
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

type RepeatQueueItem = {
    id: number;
    name: string;
    phone_normalized: string | null;
    city: string | null;
    skin_type: string | null;
    orders_count: number;
    days_since_last_order: number;
    last_product: string;
    last_order_at: string | null;
    wa_url: string | null;
};

type CustomersProps = SharedProps & {
    customers: Paginated<CustomerRow>;
    repeatOrderQueue?: RepeatQueueItem[];
    repeatDueCount?: number;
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
    const {
        auth,
        customers,
        repeatOrderQueue = [],
        repeatDueCount = 0,
        customerSummary,
        filters,
        segments,
    } = usePage<CustomersProps>().props;
    const canViewReports = Boolean(auth.user?.can_view_reports);
    const [search, setSearch] = useState(filters.search);
    const [recalculating, setRecalculating] = useState(false);

    const handleRecalculateRfm = () => {
        router.post(
            "/customers/recalculate-rfm",
            {},
            {
                preserveScroll: true,
                onStart: () => setRecalculating(true),
                onFinish: () => setRecalculating(false),
            },
        );
    };

    const navigate = (patch: Partial<CustomersProps["filters"]>) => {
        router.get(
            "/customers",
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
                            className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                        >
                            <RefreshCw
                                className={`h-3.5 w-3.5 ${recalculating ? "animate-spin" : ""}`}
                            />
                            {recalculating ? "Menghitung..." : "Perbarui Grup"}
                        </button>
                    }
                />

                {customerSummary && (
                    <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Total Pelanggan CRM
                            </p>
                            <p className="tabular-nums mt-1 text-xl font-semibold text-text-primary">
                                {customerSummary.total_customers} akun
                            </p>
                        </div>
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Akun Website junso.id
                            </p>
                            <p className="tabular-nums mt-1 text-xl font-semibold text-navy">
                                {customerSummary.web_customers} tersinkron
                            </p>
                        </div>
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Member Skin Club Aktif
                            </p>
                            <p className="tabular-nums mt-1 text-xl font-semibold text-emerald-700">
                                {customerSummary.active_members} member
                            </p>
                        </div>
                        <div className="rounded-2xl border border-border-subtle bg-surface p-3.5 shadow-xs">
                            <p className="text-[11px] font-semibold text-text-muted">
                                Total Poin Pelanggan
                            </p>
                            <p className="tabular-nums mt-1 text-xl font-semibold text-text-primary">
                                {customerSummary.points_total.toLocaleString(
                                    "id-ID",
                                )}{" "}
                                poin
                            </p>
                        </div>
                    </div>
                )}

                {repeatOrderQueue.length > 0 && (
                    <SectionCard
                        title={`Antrean Follow-Up Repeat Order Skincare (30–90 Hari · ${repeatDueCount} Pelanggan)`}
                        subtitle="Siklus habis pakai skincare 1–3 bulan. Klik Chat WA untuk kirim pesan sapaan dan tawaran restock otomatis."
                        action={
                            <button
                                type="button"
                                onClick={() =>
                                    navigate({ segment: "repeat_due" })
                                }
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Filter Semua ({repeatDueCount}) →
                            </button>
                        }
                    >
                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                            {repeatOrderQueue.slice(0, 6).map((item) => (
                                <div
                                    key={item.id}
                                    className="flex flex-col justify-between rounded-xl border border-emerald-200/70 bg-emerald-50/35 p-3.5 text-xs"
                                >
                                    <div>
                                        <div className="flex items-start justify-between gap-2">
                                            <Link
                                                href={`/customers/${item.id}`}
                                                className="font-semibold text-navy hover:underline"
                                            >
                                                {item.name}
                                            </Link>
                                            <span className="shrink-0 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-800 tabular-nums">
                                                {item.days_since_last_order} hr
                                                lalu
                                            </span>
                                        </div>
                                        <p className="mt-1 truncate text-[11px] text-text-muted">
                                            Terakhir beli:{" "}
                                            <strong className="text-text-primary">
                                                {item.last_product}
                                            </strong>
                                        </p>
                                        <p className="mt-0.5 text-[11px] text-text-muted">
                                            {item.orders_count}x belanja
                                            {item.skin_type
                                                ? ` · Kulit ${item.skin_type}`
                                                : ""}
                                            {item.city ? ` · ${item.city}` : ""}
                                        </p>
                                    </div>
                                    <div className="mt-2.5 flex items-center justify-between gap-2 border-t border-emerald-200/60 pt-2">
                                        <span className="truncate font-mono text-[11px] text-text-muted">
                                            {item.phone_normalized ||
                                                "Belum ada nomor WA"}
                                        </span>
                                        {item.wa_url ? (
                                            <a
                                                href={item.wa_url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-emerald-700 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-800"
                                            >
                                                <MessageCircle className="h-3.5 w-3.5" />
                                                Chat WA
                                            </a>
                                        ) : (
                                            <Link
                                                href={`/customers/${item.id}`}
                                                className="text-[11px] font-semibold text-navy hover:underline"
                                            >
                                                Profil →
                                            </Link>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </SectionCard>
                )}

                <div className="flex flex-col gap-2.5 rounded-2xl border border-border-subtle bg-surface p-3 shadow-xs sm:flex-row sm:items-center sm:justify-between">
                    <div className="no-scrollbar scroll-fade -mx-1 flex flex-nowrap gap-1.5 overflow-x-auto px-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 sm:[mask-image:none]">
                        <button
                            type="button"
                            onClick={() => navigate({ segment: "all" })}
                            className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                filters.segment === "all"
                                    ? "border-navy bg-navy text-white"
                                    : "border-border-subtle bg-surface-muted/50 text-text-muted hover:border-navy hover:text-text-primary"
                            }`}
                        >
                            Semua Kelompok
                        </button>
                        <button
                            type="button"
                            onClick={() => navigate({ segment: "repeat_due" })}
                            className={`inline-flex shrink-0 items-center gap-1 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                filters.segment === "repeat_due"
                                    ? "border-emerald-700 bg-emerald-700 text-white"
                                    : "border-emerald-200 bg-emerald-50/70 text-emerald-800 hover:border-emerald-600"
                            }`}
                        >
                            <Sparkles className="h-3 w-3" />
                            Waktunya Repeat Order ({repeatDueCount})
                        </button>
                        {segments.map((seg) => (
                            <button
                                key={seg.value}
                                type="button"
                                onClick={() => navigate({ segment: seg.value })}
                                className={`shrink-0 rounded-xl border px-3 py-1.5 text-xs font-semibold transition-colors ${
                                    filters.segment === seg.value
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface-muted/50 text-text-muted hover:border-navy hover:text-text-primary"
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
                            className="rounded-xl border border-border-subtle px-3.5 py-1.5 text-xs font-semibold bg-surface text-text-primary shadow-xs hover:bg-surface-muted"
                        >
                            Cari
                        </button>
                    </form>
                </div>

                {/* Tabel Desktop */}
                <div className="hidden overflow-x-auto rounded-2xl border border-border-subtle bg-surface shadow-xs md:block">
                    <table className="w-full min-w-[780px] text-left text-xs">
                        <thead className="border-b border-border-subtle bg-surface-muted/70 text-[11px] font-semibold text-text-muted">
                            <tr>
                                <th className="px-4 py-3">Pembeli</th>
                                <th className="px-4 py-3">
                                    Kelompok
                                    <InfoTip text="Segmentasi otomatis RFM berdasarkan kapan terakhir beli (Recency), seberapa sering beli (Frequency), dan total belanja (Monetary)." />
                                </th>
                                <th className="px-4 py-3">Member VIP</th>
                                <th className="px-4 py-3 text-right">
                                    Pesanan
                                </th>
                                <th className="px-4 py-3 text-right">
                                    {canViewReports
                                        ? "Total Belanja"
                                        : "Status Data"}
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
                                                className="font-semibold text-navy hover:underline"
                                            >
                                                {c.name}
                                            </Link>
                                            <p className="text-[11px] text-text-muted">
                                                {c.phone_normalized || "—"} ·{" "}
                                                {c.email || "Tanpa email"}
                                            </p>
                                            {c.city && (
                                                <p className="text-[11px] text-text-muted">
                                                    {c.city}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block rounded-md border px-2 py-0.5 text-[11px] font-semibold ${rfmBadgeClass(c.rfm_segment)}`}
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
                                                    <span className="ml-1.5 text-[11px] text-text-muted">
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
                                                    Kulit: {c.skin_type} ·{" "}
                                                    {c.points_balance} poin
                                                </p>
                                            )}
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right font-semibold">
                                            {c.orders_count}x
                                        </td>
                                        <td className="tabular-nums px-4 py-3 text-right font-semibold text-text-primary">
                                            {canViewReports &&
                                            c.total_spent !== null
                                                ? formatRupiah(c.total_spent)
                                                : "Tersedia untuk Owner"}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {formatDateTime(c.last_order_at)}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <div className="inline-flex items-center justify-end gap-1.5">
                                                {c.wa_url && (
                                                    <a
                                                        href={c.wa_url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        title="Follow-up via WhatsApp"
                                                        className="inline-flex items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-2 py-1 text-[11px] font-semibold text-emerald-800 hover:bg-emerald-100"
                                                    >
                                                        <MessageCircle className="h-3 w-3" />
                                                        WA
                                                    </a>
                                                )}
                                                <Link
                                                    href={`/customers/${c.id}`}
                                                    className="inline-flex rounded-lg border border-border-subtle px-2.5 py-1 text-[11px] font-semibold text-text-primary hover:border-navy hover:text-navy"
                                                >
                                                    Lihat Profil
                                                </Link>
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Kartu Mobile (< md) */}
                <div className="space-y-3 md:hidden">
                    {customers.data.length === 0 ? (
                        <div className="rounded-2xl border border-border-subtle bg-surface p-8 text-center text-xs text-text-muted">
                            Belum ada data pembeli pada filter ini.
                        </div>
                    ) : (
                        customers.data.map((c) => (
                            <div
                                key={c.id}
                                className="rounded-2xl border border-border-subtle bg-surface p-4"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0">
                                        <Link
                                            href={`/customers/${c.id}`}
                                            className="text-sm font-semibold text-navy hover:underline"
                                        >
                                            {c.name}
                                        </Link>
                                        <p className="text-[11px] text-text-muted">
                                            {c.phone_normalized || "—"} ·{" "}
                                            {c.city || "—"}
                                        </p>
                                        {(c.member_no || c.skin_type) && (
                                            <p className="mt-0.5 text-[11px] text-text-muted">
                                                {c.member_no
                                                    ? `VIP #${c.member_no} (${c.points_balance} poin)`
                                                    : ""}
                                                {c.member_no && c.skin_type
                                                    ? " · "
                                                    : ""}
                                                {c.skin_type || ""}
                                            </p>
                                        )}
                                    </div>
                                    <span
                                        className={`shrink-0 rounded-md border px-2 py-0.5 text-[11px] font-semibold ${rfmBadgeClass(c.rfm_segment)}`}
                                    >
                                        {c.rfm_label}
                                    </span>
                                </div>
                                <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 text-xs">
                                    <div className="text-text-muted">
                                        <span>{c.orders_count} pesanan</span>
                                        {canViewReports &&
                                        c.total_spent !== null ? (
                                            <span className="font-semibold text-text-primary">
                                                {" "}
                                                · {formatRupiah(c.total_spent)}
                                            </span>
                                        ) : null}
                                        {c.last_order_at ? (
                                            <span className="block text-[11px] text-text-muted">
                                                Terakhir:{" "}
                                                {formatDateTime(c.last_order_at)}
                                            </span>
                                        ) : null}
                                    </div>
                                    <div className="flex items-center gap-2">
                                        {c.wa_url && (
                                            <a
                                                href={c.wa_url}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1 rounded-lg bg-emerald-700 px-2.5 py-1 text-[11px] font-semibold text-white"
                                            >
                                                <MessageCircle className="h-3 w-3" />
                                                Chat WA
                                            </a>
                                        )}
                                        <Link
                                            href={`/customers/${c.id}`}
                                            className="font-semibold text-navy hover:underline"
                                        >
                                            Lihat Profil →
                                        </Link>
                                    </div>
                                </div>
                            </div>
                        ))
                    )}
                </div>

                <Pagination
                    links={customers.links}
                    lastPage={customers.last_page}
                />
            </div>
        </>
    );
}
