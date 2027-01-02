import { Head, Link, usePage } from "@inertiajs/react";
import { ArrowLeft, ExternalLink, Printer } from "lucide-react";
import type { ReactNode } from "react";
import type { SharedProps } from "@/types";

type LabelRow = {
    order_id: number;
    order_number: string;
    channel_code: string;
    channel_name: string;
    buyer_name: string;
    buyer_phone: string;
    shipping_city: string;
    shipping_provider: string;
    airwaybill_number: string;
    official_pdf_url: string | null;
    ordered_at: string | null;
    items: Array<{
        sku: string;
        barcode: string;
        product_name: string;
        variant_name: string | null;
        qty: number;
    }>;
};

type PageProps = SharedProps & {
    labels: LabelRow[];
    printedAt: string;
};

export default function ShippingLabelsPage() {
    const { labels, printedAt } = usePage<PageProps>().props;

    return (
        <div className="min-h-dvh bg-slate-100 text-slate-900 print:bg-white">
            <Head title="Cetak Label Resi Massal" />

            <style>{`
                @media print {
                    @page { size: A6 portrait; margin: 4mm; }
                    .no-print { display: none !important; }
                    .label-sheet { break-after: page; page-break-after: always; border: 1px solid #0f172a !important; box-shadow: none !important; }
                    .label-sheet:last-child { break-after: auto; page-break-after: auto; }
                    body { background: #ffffff !important; }
                }
            `}</style>

            <div className="no-print pt-safe sticky top-0 z-20 border-b border-border-subtle bg-surface">
                <div className="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-2 px-4 py-3">
                    <div className="flex items-center gap-2">
                        <Link
                            href="/orders"
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" />
                            Kembali ke Pesanan
                        </Link>
                        <span className="text-xs font-medium text-slate-500">
                            {labels.length} label siap cetak (ukuran termal A6)
                        </span>
                    </div>
                    <button
                        type="button"
                        onClick={() => window.print()}
                        className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-navy px-4 text-xs font-semibold text-white hover:bg-navy-hover"
                    >
                        <Printer className="h-3.5 w-3.5" />
                        Cetak Semua Label ({labels.length})
                    </button>
                </div>
            </div>

            <main className="mx-auto max-w-5xl p-4 print:max-w-none print:p-0">
                {labels.length === 0 ? (
                    <div className="rounded-[10px] border border-slate-200 bg-white p-10 text-center text-sm text-slate-500">
                        Belum ada pesanan terpilih untuk dicetak label resinya.
                    </div>
                ) : (
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2 print:block">
                        {labels.map((label) => (
                            <article
                                key={label.order_id}
                                className="label-sheet flex flex-col justify-between rounded-xl border border-slate-300 bg-white p-4 shadow-xs print:rounded-none"
                            >
                                <div>
                                    <div className="flex items-center justify-between border-b-2 border-slate-900 pb-2">
                                        <div>
                                            <p className="text-sm font-black tracking-tight text-slate-900">
                                                JUNSO OFFICIAL
                                            </p>
                                            <p className="text-[10px] font-semibold text-slate-600 uppercase">
                                                {label.channel_name}
                                            </p>
                                        </div>
                                        <span className="rounded border border-slate-900 px-2 py-0.5 text-[11px] font-bold">
                                            {label.shipping_provider}
                                        </span>
                                    </div>

                                    <div className="mt-2.5 rounded-lg border border-slate-300 bg-slate-50 px-3 py-2 text-center">
                                        <p className="text-[10px] font-semibold tracking-wider text-slate-500 uppercase">
                                            Nomor Resi / AWB
                                        </p>
                                        <p className="mt-0.5 font-mono text-base font-extrabold tracking-wide text-slate-950">
                                            {label.airwaybill_number}
                                        </p>
                                        <p className="font-mono text-[10px] text-slate-600">
                                            Order #{label.order_number}
                                        </p>
                                    </div>

                                    <div className="mt-2.5 grid grid-cols-2 gap-2 border-b border-dashed border-slate-300 pb-2.5 text-[11px]">
                                        <div>
                                            <p className="text-[10px] font-semibold text-slate-500 uppercase">
                                                Penerima
                                            </p>
                                            <p className="font-bold text-slate-900">
                                                {label.buyer_name}
                                            </p>
                                            <p className="text-slate-600">
                                                {label.buyer_phone}
                                            </p>
                                            <p className="text-slate-700">
                                                {label.shipping_city}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-[10px] font-semibold text-slate-500 uppercase">
                                                Pengirim
                                            </p>
                                            <p className="font-bold text-slate-900">
                                                Gudang JUNSO Indonesia
                                            </p>
                                            <p className="text-slate-600">
                                                junso.id
                                            </p>
                                        </div>
                                    </div>

                                    <div className="mt-2 overflow-x-auto print:overflow-visible">
                                        <table className="w-full min-w-[240px] text-left text-[11px] print:min-w-0">
                                            <thead>
                                                <tr className="border-b border-slate-200 text-[10px] text-slate-500">
                                                    <th className="py-1">SKU</th>
                                                    <th className="py-1">Item</th>
                                                    <th className="py-1 text-right">
                                                        Qty
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-100">
                                                {label.items.map((it, idx) => (
                                                    <tr key={idx}>
                                                        <td className="py-1 font-mono font-bold text-slate-900">
                                                            {it.sku}
                                                        </td>
                                                        <td className="py-1 pr-2 text-slate-800">
                                                            {it.product_name}
                                                            {it.variant_name
                                                                ? ` (${it.variant_name})`
                                                                : ""}
                                                        </td>
                                                        <td className="py-1 text-right font-bold tabular-nums">
                                                            x{it.qty}
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <div className="mt-3 flex items-center justify-between border-t border-slate-200 pt-2 text-[10px] text-slate-500">
                                    <span>
                                        Dicetak{" "}
                                        {new Date(printedAt).toLocaleString(
                                            "id-ID",
                                            { timeZone: "Asia/Jakarta" },
                                        )}
                                    </span>
                                    {label.official_pdf_url && (
                                        <a
                                            href={label.official_pdf_url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="no-print inline-flex items-center gap-1 font-semibold text-navy hover:underline"
                                        >
                                            PDF Resmi
                                            <ExternalLink className="h-3 w-3" />
                                        </a>
                                    )}
                                </div>
                            </article>
                        ))}
                    </div>
                )}
            </main>
        </div>
    );
}

ShippingLabelsPage.layout = (page: ReactNode) => page;
