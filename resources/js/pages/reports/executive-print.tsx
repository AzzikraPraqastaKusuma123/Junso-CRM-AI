import { Head, Link, router, usePage } from "@inertiajs/react";
import { ArrowLeft, Printer } from "lucide-react";
import type { ReactNode } from "react";
import { formatRupiah } from "@/lib/format";
import type { SharedProps } from "@/types";

type PrintReportProps = SharedProps & {
    period: string;
    periodLabel: string;
    generatedAt: string;
    kpis: {
        gross_revenue: number;
        net_payout: number;
        platform_fees: number;
        total_orders: number;
        total_units: number;
        avg_order_value: number;
        total_customers: number;
        active_vips: number;
        low_stock_count: number;
    };
    erpKpis: {
        cogs_total: number;
        packaging_total: number;
        gross_profit: number;
        expenses_total: number;
        net_profit: number;
        net_margin_pct: number;
    };
    channelProfitability: Array<{
        channel_id: number;
        channel_code: string;
        channel_name: string;
        orders_count: number;
        units_sold: number;
        gross_revenue: number;
        platform_fee: number;
        net_payout: number;
        cogs_total: number;
        packaging_total: number;
        direct_expenses: number;
        net_profit: number;
    }>;
    bestSellers: Array<{
        sku: string;
        product_name: string;
        qty: number;
        revenue: number;
    }>;
    salesSnapshot: {
        days: number;
        live?: {
            sessions: number;
            views: number;
            orders: number;
            gmv: number;
        };
        content?: {
            posts: number;
            views: number;
            orders: number;
            gmv: number;
        };
    };
    restockAlerts: Array<{
        master_sku_id: number;
        sku: string;
        name: string;
        effective_stock: number;
        safety_buffer: number;
        sold_30d: number;
        avg_daily_sales: number;
        days_of_inventory: number | null;
        estimated_stockout_date: string | null;
        suggested_po_qty: number;
        urgency: "critical" | "warning" | "safe" | "idle";
    }>;
};

const PERIOD_OPTIONS = [
    { key: "today", label: "Hari Ini" },
    { key: "30d", label: "30 Hari" },
    { key: "this_month", label: "Bulan Ini" },
    { key: "this_year", label: "Tahun Ini" },
    { key: "all", label: "Semua" },
];

export default function ExecutivePrintReport() {
    const {
        period,
        periodLabel,
        generatedAt,
        kpis,
        erpKpis,
        channelProfitability,
        bestSellers,
        salesSnapshot,
        restockAlerts,
    } = usePage<PrintReportProps>().props;

    const changePeriod = (next: string) => {
        router.get(
            "/reports/executive-print",
            { period: next },
            { replace: true },
        );
    };

    return (
        <div className="min-h-dvh bg-slate-100 text-slate-900 print:bg-white">
            <Head title={`Laporan Eksekutif · ${periodLabel}`} />

            <style>{`
                @media print {
                    @page { size: A4; margin: 12mm; }
                    .no-print { display: none !important; }
                    body { background: #ffffff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
                }
            `}</style>

            {/* Toolbar (tersembunyi saat cetak PDF) */}
            <div className="no-print pt-safe sticky top-0 z-20 border-b border-border-subtle bg-surface">
                <div className="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <div className="flex flex-wrap items-center gap-2">
                        <Link
                            href="/owner"
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" />
                            Kembali
                        </Link>
                        <div className="flex flex-wrap items-center gap-1">
                            {PERIOD_OPTIONS.map((opt) => (
                                <button
                                    key={opt.key}
                                    type="button"
                                    onClick={() => changePeriod(opt.key)}
                                    className={`rounded-lg px-2.5 py-1.5 text-xs font-semibold ${
                                        period === opt.key
                                            ? "bg-navy text-white"
                                            : "border border-slate-200 bg-white text-slate-600 hover:text-slate-900"
                                    }`}
                                >
                                    {opt.label}
                                </button>
                            ))}
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover"
                    >
                        <Printer className="h-3.5 w-3.5" />
                        Cetak / Simpan PDF
                    </button>
                </div>
            </div>

            {/* Dokumen A4 */}
            <main className="mx-auto my-4 max-w-4xl rounded-[10px] border border-slate-200 bg-white p-5 shadow-sm sm:p-8 print:my-0 print:max-w-none print:rounded-none print:border-0 print:p-0 print:shadow-none">
                {/* Kop Laporan */}
                <header className="flex flex-wrap items-start justify-between gap-4 border-b-2 border-[#09103A] pb-4 print:break-inside-avoid">
                    <div>
                        <p className="text-[11px] font-bold tracking-wider text-[#09103A] uppercase">
                            JUNSO OMNICHANNEL CRM · LAPORAN EKSEKUTIF
                        </p>
                        <h1 className="mt-1 text-xl font-bold text-slate-900 sm:text-2xl">
                            Ringkasan Bisnis dan Profitabilitas ({periodLabel})
                        </h1>
                        <p className="mt-0.5 text-xs text-slate-500">
                            100% Data Riil Database · Website junso.id, Shopee,
                            dan TikTok Shop
                        </p>
                    </div>
                    <div className="text-left text-xs text-slate-500 sm:text-right">
                        <p className="font-semibold text-slate-800">
                            Dicetak: {generatedAt}
                        </p>
                        <p>Rahasia Internal Owner</p>
                    </div>
                </header>

                {/* 1. Ringkasan Keuangan */}
                <section className="mt-5 print:break-inside-avoid">
                    <h2 className="text-xs font-bold tracking-wide text-[#09103A] uppercase">
                        1. Kinerja Keuangan dan Margin
                    </h2>
                    <div className="mt-2.5 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                        <MetricBox
                            label="Omzet Bruto"
                            value={formatRupiah(kpis.gross_revenue)}
                            sub={`${kpis.total_orders} order · ${kpis.total_units} pcs`}
                        />
                        <MetricBox
                            label="Net Payout Kanal"
                            value={formatRupiah(kpis.net_payout)}
                            sub={`Fee: -${formatRupiah(kpis.platform_fees)}`}
                        />
                        <MetricBox
                            label="HPP + Biaya Operasional"
                            value={formatRupiah(
                                erpKpis.cogs_total +
                                    erpKpis.packaging_total +
                                    erpKpis.expenses_total,
                            )}
                            sub={`HPP: ${formatRupiah(erpKpis.cogs_total + erpKpis.packaging_total)}`}
                        />
                        <MetricBox
                            label="Laba Bersih Riil"
                            value={formatRupiah(erpKpis.net_profit)}
                            sub={`Margin Bersih: ${erpKpis.net_margin_pct}%`}
                            highlight
                        />
                    </div>
                </section>

                {/* 2. Profitabilitas per Kanal */}
                <section className="mt-6 print:break-inside-avoid">
                    <h2 className="text-xs font-bold tracking-wide text-[#09103A] uppercase">
                        2. Profitabilitas per Kanal Penjualan
                    </h2>
                    <div className="mt-2 overflow-x-auto print:overflow-visible">
                        <table className="w-full min-w-[540px] border-collapse text-xs tabular-nums print:min-w-0">
                            <thead>
                                <tr className="border-b border-slate-300 bg-slate-50 text-[11px] text-slate-600">
                                    <th className="px-2.5 py-2 text-left font-semibold">
                                        Kanal
                                    </th>
                                    <th className="px-2.5 py-2 text-right font-semibold">
                                        Order / Unit
                                    </th>
                                    <th className="px-2.5 py-2 text-right font-semibold">
                                        Omzet Bruto
                                    </th>
                                    <th className="px-2.5 py-2 text-right font-semibold">
                                        Fee Kanal
                                    </th>
                                    <th className="px-2.5 py-2 text-right font-semibold">
                                        HPP dan Biaya
                                    </th>
                                    <th className="px-2.5 py-2 text-right font-semibold">
                                        Profit Bersih
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200">
                                {channelProfitability.map((ch) => (
                                    <tr key={ch.channel_id}>
                                        <td className="px-2.5 py-2 font-semibold text-slate-900">
                                            {ch.channel_name}
                                        </td>
                                        <td className="px-2.5 py-2 text-right">
                                            {ch.orders_count} / {ch.units_sold}{" "}
                                            pcs
                                        </td>
                                        <td className="px-2.5 py-2 text-right">
                                            {formatRupiah(ch.gross_revenue)}
                                        </td>
                                        <td className="px-2.5 py-2 text-right text-slate-600">
                                            -{formatRupiah(ch.platform_fee)}
                                        </td>
                                        <td className="px-2.5 py-2 text-right text-slate-600">
                                            -
                                            {formatRupiah(
                                                ch.cogs_total +
                                                    ch.packaging_total +
                                                    ch.direct_expenses,
                                            )}
                                        </td>
                                        <td
                                            className={`px-2.5 py-2 text-right font-bold ${ch.net_profit >= 0 ? "text-emerald-700" : "text-rose-700"}`}
                                        >
                                            {formatRupiah(ch.net_profit)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>

                {/* 3. Produk Terlaris dan Performa LIVE/Konten */}
                <section className="mt-6 grid grid-cols-1 gap-5 md:grid-cols-2 print:break-inside-avoid">
                    <div>
                        <h2 className="text-xs font-bold tracking-wide text-[#09103A] uppercase">
                            3. Produk Terlaris ({periodLabel})
                        </h2>
                        {bestSellers.length === 0 ? (
                            <p className="mt-2 text-xs text-slate-500">
                                Belum ada penjualan pada periode ini.
                            </p>
                        ) : (
                            <div className="overflow-x-auto print:overflow-visible">
                                <table className="mt-2 w-full min-w-[440px] text-xs tabular-nums print:min-w-0">
                                    <thead>
                                        <tr className="border-b border-slate-300 bg-slate-50 text-[11px] text-slate-600">
                                            <th className="px-2 py-1.5 text-left font-semibold">
                                                Produk
                                            </th>
                                            <th className="px-2 py-1.5 text-right font-semibold whitespace-nowrap">
                                                Qty
                                            </th>
                                            <th className="px-2 py-1.5 text-right font-semibold whitespace-nowrap">
                                                Omzet
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-200">
                                        {bestSellers.map((b) => (
                                            <tr key={b.sku}>
                                                <td className="px-2 py-1.5">
                                                    <span className="font-mono text-[11px] font-semibold text-[#09103A]">
                                                        {b.sku}
                                                    </span>
                                                    <p className="line-clamp-2 text-[11px] text-slate-600">
                                                        {b.product_name}
                                                    </p>
                                                </td>
                                                <td className="px-2 py-1.5 text-right font-semibold whitespace-nowrap">
                                                    {b.qty}
                                                </td>
                                                <td className="px-2 py-1.5 text-right font-semibold whitespace-nowrap">
                                                    {formatRupiah(b.revenue)}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </div>

                    <div>
                        <h2 className="text-xs font-bold tracking-wide text-[#09103A] uppercase">
                            4. Ringkasan LIVE, Konten dan Pelanggan
                        </h2>
                        <div className="mt-2 space-y-2 text-xs">
                            <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                                <p className="font-semibold text-slate-800">
                                    TikTok LIVE (30 Hari Terakhir)
                                </p>
                                <p className="mt-1 tabular-nums text-slate-600">
                                    {(
                                        salesSnapshot?.live?.sessions ?? 0
                                    ).toLocaleString("id-ID")}{" "}
                                    sesi ·{" "}
                                    {(
                                        salesSnapshot?.live?.views ?? 0
                                    ).toLocaleString("id-ID")}{" "}
                                    penonton ·{" "}
                                    {(
                                        salesSnapshot?.live?.orders ?? 0
                                    ).toLocaleString("id-ID")}{" "}
                                    order · GMV{" "}
                                    <strong>
                                        {formatRupiah(
                                            salesSnapshot?.live?.gmv ?? 0,
                                        )}
                                    </strong>
                                </p>
                            </div>
                            <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                                <p className="font-semibold text-slate-800">
                                    Konten Video (30 Hari Terakhir)
                                </p>
                                <p className="mt-1 tabular-nums text-slate-600">
                                    {(
                                        salesSnapshot?.content?.posts ?? 0
                                    ).toLocaleString("id-ID")}{" "}
                                    video ·{" "}
                                    {(
                                        salesSnapshot?.content?.views ?? 0
                                    ).toLocaleString("id-ID")}{" "}
                                    tayangan · GMV{" "}
                                    <strong>
                                        {formatRupiah(
                                            salesSnapshot?.content?.gmv ?? 0,
                                        )}
                                    </strong>
                                </p>
                            </div>
                            <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-3">
                                <p className="font-semibold text-slate-800">
                                    Basis Pelanggan CRM
                                </p>
                                <p className="mt-1 tabular-nums text-slate-600">
                                    Total{" "}
                                    <strong>
                                        {kpis.total_customers.toLocaleString(
                                            "id-ID",
                                        )}
                                    </strong>{" "}
                                    pelanggan · Member VIP Aktif:{" "}
                                    <strong>{kpis.active_vips}</strong> ·
                                    Rata-rata order:{" "}
                                    <strong>
                                        {formatRupiah(kpis.avg_order_value)}
                                    </strong>
                                </p>
                            </div>
                        </div>
                    </div>
                </section>

                {/* 5. Prediksi Stok Habis dan Rekomendasi PO */}
                <section className="mt-6 print:break-inside-avoid">
                    <h2 className="text-xs font-bold tracking-wide text-[#09103A] uppercase">
                        5. Prediksi Stok Habis dan Rekomendasi Restock Maklon
                    </h2>
                    {restockAlerts.length === 0 ? (
                        <p className="mt-2 text-xs text-slate-500">
                            Seluruh stok SKU berada pada level aman.
                        </p>
                    ) : (
                        <div className="mt-2 overflow-x-auto print:overflow-visible">
                            <table className="w-full min-w-[540px] border-collapse text-xs tabular-nums print:min-w-0">
                                <thead>
                                    <tr className="border-b border-slate-300 bg-slate-50 text-[11px] text-slate-600">
                                        <th className="px-2.5 py-1.5 text-left font-semibold">
                                            SKU dan Nama Produk
                                        </th>
                                        <th className="px-2.5 py-1.5 text-right font-semibold">
                                            Stok Gudang
                                        </th>
                                        <th className="px-2.5 py-1.5 text-right font-semibold">
                                            Terjual (30h)
                                        </th>
                                        <th className="px-2.5 py-1.5 text-right font-semibold">
                                            Est. Habis
                                        </th>
                                        <th className="px-2.5 py-1.5 text-right font-semibold">
                                            Saran PO (45h)
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200">
                                    {restockAlerts.map((item) => (
                                        <tr key={item.master_sku_id}>
                                            <td className="px-2.5 py-1.5">
                                                <span className="font-mono font-semibold text-[#09103A]">
                                                    {item.sku}
                                                </span>{" "}
                                                — {item.name}
                                            </td>
                                            <td className="px-2.5 py-1.5 text-right font-semibold">
                                                {item.effective_stock} pcs
                                            </td>
                                            <td className="px-2.5 py-1.5 text-right">
                                                {item.sold_30d} pcs (
                                                {item.avg_daily_sales}/hr)
                                            </td>
                                            <td
                                                className={`px-2.5 py-1.5 text-right font-semibold ${
                                                    item.urgency === "critical"
                                                        ? "text-rose-700"
                                                        : item.urgency ===
                                                            "warning"
                                                          ? "text-amber-700"
                                                          : "text-emerald-700"
                                                }`}
                                            >
                                                {item.days_of_inventory !== null
                                                    ? `±${item.days_of_inventory} hari`
                                                    : "Di bawah buffer"}
                                            </td>
                                            <td className="px-2.5 py-1.5 text-right font-bold text-[#09103A]">
                                                {item.suggested_po_qty > 0
                                                    ? `+${item.suggested_po_qty} pcs`
                                                    : "Aman"}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <footer className="mt-8 border-t border-slate-200 pt-3 text-[11px] text-slate-400">
                    Dokumen ini dihasilkan otomatis oleh Junso Omnichannel CRM
                    AI dari transaksi asli yang terverifikasi.
                </footer>
            </main>
        </div>
    );
}

function MetricBox({
    label,
    value,
    sub,
    highlight = false,
}: {
    label: string;
    value: string;
    sub: string;
    highlight?: boolean;
}) {
    return (
        <div
            className={`rounded-xl border p-3 print:break-inside-avoid ${
                highlight
                    ? "border-[#09103A] bg-[#09103A] text-white"
                    : "border-slate-200 bg-slate-50/70 text-slate-900"
            }`}
        >
            <p
                className={`text-[11px] font-medium ${highlight ? "text-white/80" : "text-slate-500"}`}
            >
                {label}
            </p>
            <p className="mt-1 text-base font-bold tabular-nums sm:text-lg">
                {value}
            </p>
            <p
                className={`mt-0.5 text-[10px] ${highlight ? "text-white/85" : "text-slate-500"}`}
            >
                {sub}
            </p>
        </div>
    );
}

ExecutivePrintReport.layout = (page: ReactNode) => page;
