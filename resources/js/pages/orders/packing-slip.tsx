import { Head, Link, router, usePage } from "@inertiajs/react";
import { ArrowLeft, PackageCheck, Printer } from "lucide-react";
import type { ReactNode } from "react";
import type { SharedProps } from "@/types";

type PackingSlipOrder = {
    id: number;
    order_number: string;
    channel_code: string | null;
    channel_name: string;
    status_label: string;
    buyer_name: string;
    buyer_phone: string | null;
    shipping_city: string | null;
    shipping_provider: string | null;
    shipping_service: string | null;
    airwaybill_number: string | null;
    ordered_at: string;
    total_qty: number;
    items: Array<{
        id: number;
        sku: string;
        product_name: string;
        variant_name: string | null;
        qty: number;
    }>;
};

type PackingSlipProps = SharedProps & {
    generatedAt: string;
    orders: PackingSlipOrder[];
    pickList: Array<{ sku: string; product_name: string; total_qty: number }>;
    filterStatus: string;
};

export default function PackingSlipPage() {
    const { generatedAt, orders, pickList, filterStatus } =
        usePage<PackingSlipProps>().props;

    const switchStatus = (status: string) => {
        router.get("/orders/packing-slip", { status }, { replace: true });
    };

    return (
        <div className="min-h-dvh bg-slate-100 text-slate-900 print:bg-white">
            <Head title="Packing Slip dan Pick List" />

            <style>{`
                @media print {
                    @page { size: A4; margin: 10mm; }
                    .no-print { display: none !important; }
                    .slip-card { break-inside: avoid; page-break-inside: avoid; }
                    body { background: #ffffff !important; }
                }
            `}</style>

            <div className="no-print pt-safe sticky top-0 z-20 border-b border-border-subtle bg-surface">
                <div className="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <div className="flex flex-wrap items-center gap-2">
                        <Link
                            href="/orders"
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" />
                            Kembali ke Pesanan
                        </Link>
                        {[
                            { key: "ready_to_ship", label: "Siap Dikemas" },
                            { key: "processing", label: "Diproses" },
                            { key: "shipped", label: "Dikirim" },
                        ].map((s) => (
                            <button
                                key={s.key}
                                type="button"
                                onClick={() => switchStatus(s.key)}
                                className={`rounded-lg px-2.5 py-1.5 text-xs font-semibold ${
                                    filterStatus === s.key
                                        ? "bg-navy text-white"
                                        : "border border-slate-200 bg-white text-slate-600"
                                }`}
                            >
                                {s.label}
                            </button>
                        ))}
                    </div>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white transition-colors hover:bg-navy-hover"
                    >
                        <Printer className="h-3.5 w-3.5" />
                        Cetak Packing Slip ({orders.length})
                    </button>
                </div>
            </div>

            <main className="mx-auto my-4 max-w-4xl space-y-4 px-3 sm:px-4 print:my-0 print:max-w-none print:px-0">
                {/* Pick List Rekap Pengambilan Gudang */}
                <section className="rounded-[10px] border border-slate-200 bg-white p-5 shadow-xs print:rounded-none print:border-slate-300 print:shadow-none">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 pb-3">
                        <div className="flex items-center gap-2">
                            <PackageCheck className="h-5 w-5 text-navy" />
                            <div>
                                <h1 className="text-base font-bold text-slate-900">
                                    Rekap Pengambilan Barang Gudang
                                </h1>
                                <p className="text-[11px] text-slate-500">
                                    {orders.length} pesanan · Dicetak{" "}
                                    {generatedAt}
                                </p>
                            </div>
                        </div>
                    </div>

                    {pickList.length === 0 ? (
                        <p className="py-6 text-center text-xs text-slate-500">
                            Tidak ada pesanan pada status ini yang perlu
                            dikemas.
                        </p>
                    ) : (
                        <div className="mt-3 overflow-x-auto">
                            <table className="w-full text-xs tabular-nums">
                                <thead>
                                    <tr className="border-b border-slate-200 bg-slate-50 text-[11px] text-slate-600">
                                        <th className="w-10 px-2 py-1.5 text-center font-semibold">
                                            Cek
                                        </th>
                                        <th className="px-2 py-1.5 text-left font-semibold">
                                            SKU
                                        </th>
                                        <th className="px-2 py-1.5 text-left font-semibold">
                                            Nama Produk
                                        </th>
                                        <th className="px-2 py-1.5 text-right font-semibold">
                                            Total Ambil
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-200">
                                    {pickList.map((row) => (
                                        <tr key={row.sku}>
                                            <td className="px-2 py-1.5 text-center">
                                                <span className="inline-block h-3.5 w-3.5 rounded border border-slate-400" />
                                            </td>
                                            <td className="px-2 py-1.5 font-mono font-semibold text-navy">
                                                {row.sku}
                                            </td>
                                            <td className="px-2 py-1.5 text-slate-800">
                                                {row.product_name}
                                            </td>
                                            <td className="px-2 py-1.5 text-right text-sm font-bold text-slate-900">
                                                {row.total_qty} pcs
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                {/* Lembar Packing Slip per Pesanan */}
                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 print:grid-cols-2">
                    {orders.map((ord) => (
                        <article
                            key={ord.id}
                            className="slip-card rounded-[10px] border border-slate-300 bg-white p-4 text-xs shadow-xs print:rounded-lg print:shadow-none"
                        >
                            <div className="flex items-start justify-between gap-2 border-b border-dashed border-slate-300 pb-2.5">
                                <div>
                                    <p className="text-[10px] font-bold tracking-wider text-slate-500 uppercase">
                                        JUNSO PACKING SLIP · {ord.channel_name}
                                    </p>
                                    <p className="mt-0.5 font-mono text-sm font-bold text-navy">
                                        {ord.order_number}
                                    </p>
                                    <p className="text-[11px] text-slate-500">
                                        {ord.ordered_at}
                                    </p>
                                </div>
                                <div className="text-right">
                                    <span className="inline-block rounded border border-slate-300 bg-slate-50 px-2 py-0.5 text-[10px] font-bold">
                                        {ord.total_qty} PCS
                                    </span>
                                    {ord.airwaybill_number && (
                                        <p className="mt-1 font-mono text-[10px] text-slate-700">
                                            Resi: {ord.airwaybill_number}
                                        </p>
                                    )}
                                </div>
                            </div>

                            <div className="mt-2 text-[11px]">
                                <p className="font-semibold text-slate-900">
                                    Penerima: {ord.buyer_name}
                                </p>
                                <p className="text-slate-600">
                                    {ord.shipping_city || "Kota tidak tercatat"}
                                    {ord.shipping_provider
                                        ? ` · ${ord.shipping_provider}`
                                        : ""}
                                    {ord.shipping_service
                                        ? ` (${ord.shipping_service})`
                                        : ""}
                                </p>
                            </div>

                            <div className="mt-2.5 overflow-x-auto print:overflow-visible">
                                <table className="w-full min-w-[280px] border-t border-slate-200 text-[11px] tabular-nums print:min-w-0">
                                    <thead>
                                        <tr className="border-b border-slate-200 text-slate-500">
                                            <th className="w-6 py-1 text-center">
                                                ✓
                                            </th>
                                            <th className="py-1 text-left">
                                                SKU / Produk
                                            </th>
                                            <th className="py-1 text-right">Qty</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {ord.items.map((it) => (
                                            <tr key={it.id}>
                                                <td className="py-1.5 text-center">
                                                    <span className="inline-block h-3 w-3 rounded border border-slate-400" />
                                                </td>
                                                <td className="py-1.5 pr-2">
                                                    <span className="break-all font-mono font-semibold text-navy">
                                                        {it.sku}
                                                    </span>
                                                    <p className="text-slate-700">
                                                        {it.product_name}
                                                        {it.variant_name
                                                            ? ` (${it.variant_name})`
                                                            : ""}
                                                    </p>
                                                </td>
                                                <td className="py-1.5 text-right text-xs font-bold whitespace-nowrap">
                                                    x{it.qty}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-dashed border-slate-200 pt-2 text-[10px] text-slate-500">
                                <span>Petugas Packing: _______________</span>
                                <span>QC: [ ]</span>
                            </div>
                        </article>
                    ))}
                </div>
            </main>
        </div>
    );
}

PackingSlipPage.layout = (page: ReactNode) => page;
