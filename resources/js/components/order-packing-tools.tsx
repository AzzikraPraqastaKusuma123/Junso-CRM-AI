import {
    CheckCircle2,
    PackageCheck,
    ScanBarcode,
    Search,
    X,
} from "lucide-react";
import { useRef, useState } from "react";
import { btn } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { csrfHeaders } from "@/lib/instant-chat";

type ScannedOrderItem = {
    id: number;
    sku: string;
    barcode: string;
    product_name: string;
    variant_name: string | null;
    qty: number;
};

type ScannedOrder = {
    id: number;
    order_number: string;
    channel_name: string;
    status_unified: string;
    buyer_name: string;
    shipping_city: string | null;
    airwaybill_number: string | null;
    qc_status: string | null;
    items: ScannedOrderItem[];
};

export function PackingScanModal({
    open,
    onClose,
    onVerified,
}: {
    open: boolean;
    onClose: () => void;
    onVerified?: () => void;
}) {
    const [scanCode, setScanCode] = useState("");
    const [skuInput, setSkuInput] = useState("");
    const [loading, setLoading] = useState(false);
    const [verifying, setVerifying] = useState(false);
    const [order, setOrder] = useState<ScannedOrder | null>(null);
    const [counts, setCounts] = useState<Record<string, number>>({});
    const [feedback, setFeedback] = useState<{
        ok: boolean;
        text: string;
    } | null>(null);
    const skuRef = useRef<HTMLInputElement | null>(null);
    useModalBehavior(open, onClose);

    if (!open) return null;

    const handleLookup = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!scanCode.trim() || loading) return;
        setLoading(true);
        setFeedback(null);
        try {
            const res = await fetch(
                `/orders/packing-scan/lookup?code=${encodeURIComponent(scanCode.trim())}`,
                {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                },
            );
            const data = (await res.json().catch(() => ({}))) as {
                ok?: boolean;
                order?: ScannedOrder;
                message?: string;
            };
            if (res.ok && data.ok && data.order) {
                setOrder(data.order);
                const init: Record<string, number> = {};
                for (const item of data.order.items) {
                    init[item.sku.toUpperCase()] = 0;
                }
                setCounts(init);
                setFeedback({
                    ok: true,
                    text: String(data.message || "Pesanan ditemukan."),
                });
                window.setTimeout(() => skuRef.current?.focus(), 60);
            } else {
                setOrder(null);
                setFeedback({
                    ok: false,
                    text: String(
                        data.message ||
                            `Pesanan tidak ditemukan (HTTP ${res.status}).`,
                    ),
                });
            }
        } catch {
            setFeedback({
                ok: false,
                text: "Gagal mencari pesanan berdasarkan resi.",
            });
        } finally {
            setLoading(false);
        }
    };

    const handleSkuScan = (e: React.FormEvent) => {
        e.preventDefault();
        if (!order || !skuInput.trim()) return;
        const raw = skuInput.trim().toUpperCase();
        const match = order.items.find(
            (it) =>
                it.sku.toUpperCase() === raw ||
                (it.barcode && it.barcode.toUpperCase() === raw),
        );
        if (!match) {
            setFeedback({
                ok: false,
                text: `Barcode atau SKU "${raw}" tidak termasuk dalam pesanan #${order.order_number}.`,
            });
            setSkuInput("");
            return;
        }
        const key = match.sku.toUpperCase();
        setCounts((prev) => ({ ...prev, [key]: (prev[key] ?? 0) + 1 }));
        setFeedback({
            ok: true,
            text: `Terbaca: ${match.product_name} (${match.sku}).`,
        });
        setSkuInput("");
    };

    const allMatched =
        order !== null &&
        order.items.length > 0 &&
        order.items.every(
            (it) => (counts[it.sku.toUpperCase()] ?? 0) === it.qty,
        );

    const handleVerify = async () => {
        if (!order || verifying) return;
        setVerifying(true);
        setFeedback(null);
        try {
            const res = await fetch(`/orders/${order.id}/packing-scan/verify`, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    ...csrfHeaders(),
                },
                body: JSON.stringify({
                    scanned_awb: order.airwaybill_number || scanCode.trim(),
                    scanned_counts: counts,
                }),
            });
            const data = (await res.json().catch(() => ({}))) as {
                ok?: boolean;
                message?: string;
            };
            setFeedback({
                ok: Boolean(res.ok && data.ok),
                text: String(
                    data.message ||
                        (res.ok && data.ok
                            ? "Verifikasi packing selesai."
                            : `Verifikasi gagal (HTTP ${res.status}).`),
                ),
            });
            if (res.ok && data.ok) {
                onVerified?.();
            }
        } catch {
            setFeedback({
                ok: false,
                text: "Gagal menyimpan hasil verifikasi packing.",
            });
        } finally {
            setVerifying(false);
        }
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Scan Packing Barcode dan Resi"
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/45 p-4"
        >
            <div className="flex max-h-[90dvh] w-full max-w-2xl flex-col overflow-hidden rounded-[12px] border border-border-subtle bg-surface shadow-lg">
                <div className="flex shrink-0 items-center justify-between border-b border-border-subtle px-5 py-3.5">
                    <div className="flex items-center gap-2">
                        <ScanBarcode className="h-4 w-4 text-navy" />
                        <h2 className="text-sm font-semibold text-text-primary">
                            Scan Packing Barcode dan Resi
                        </h2>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                        aria-label="Tutup"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <div className="min-h-0 flex-1 space-y-4 overflow-y-auto p-5">
                    <form
                        onSubmit={handleLookup}
                        className="flex flex-wrap gap-2"
                    >
                        <input
                            type="text"
                            autoFocus
                            value={scanCode}
                            onChange={(e) => setScanCode(e.target.value)}
                            placeholder="Scan atau ketik nomor resi / nomor pesanan..."
                            className="h-9 flex-1 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy"
                        />
                        <button
                            type="submit"
                            disabled={loading}
                            className={btn.primary}
                        >
                            <Search className="h-3.5 w-3.5" />
                            {loading ? "Mencari..." : "Cari Pesanan"}
                        </button>
                    </form>

                    {feedback && (
                        <div
                            className={`rounded-xl border px-3.5 py-2.5 text-xs ${
                                feedback.ok
                                    ? "border-emerald-200 bg-emerald-50/70 text-emerald-900"
                                    : "border-rose-200 bg-rose-50/70 text-rose-900"
                            }`}
                        >
                            {feedback.text}
                        </div>
                    )}

                    {order && (
                        <div className="space-y-3 rounded-xl border border-border-subtle bg-surface-muted/40 p-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <p className="font-mono text-xs font-semibold text-navy">
                                        {order.order_number}
                                    </p>
                                    <p className="text-xs text-text-muted">
                                        {order.buyer_name} ·{" "}
                                        {order.channel_name}
                                        {order.airwaybill_number
                                            ? ` · Resi ${order.airwaybill_number}`
                                            : ""}
                                    </p>
                                </div>
                                {order.qc_status && (
                                    <span className="rounded-md border border-border-subtle bg-surface px-2 py-0.5 text-[11px] font-semibold text-text-secondary">
                                        QC: {order.qc_status}
                                    </span>
                                )}
                            </div>

                            <form
                                onSubmit={handleSkuScan}
                                className="flex flex-wrap gap-2"
                            >
                                <input
                                    ref={skuRef}
                                    type="text"
                                    value={skuInput}
                                    onChange={(e) =>
                                        setSkuInput(e.target.value)
                                    }
                                    placeholder="Scan barcode produk atau ketik kode SKU lalu tekan Enter..."
                                    className="h-9 flex-1 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] text-text-primary outline-none focus:border-navy"
                                />
                                <button type="submit" className={btn.secondary}>
                                    Tambah Scan
                                </button>
                            </form>

                            <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-border-subtle bg-surface-muted/60 text-[11px] text-text-muted">
                                        <tr>
                                            <th className="px-3 py-2">SKU</th>
                                            <th className="px-3 py-2">Produk</th>
                                            <th className="px-3 py-2 text-right">
                                                Wajib
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                Hasil Scan
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {order.items.map((item) => {
                                            const key = item.sku.toUpperCase();
                                            const scanned = counts[key] ?? 0;
                                            const matched =
                                                scanned === item.qty;
                                            return (
                                                <tr key={item.id}>
                                                    <td className="px-3 py-2 font-mono font-semibold text-navy">
                                                        {item.sku}
                                                    </td>
                                                    <td className="px-3 py-2 text-text-primary">
                                                        {item.product_name}
                                                        {item.variant_name
                                                            ? ` (${item.variant_name})`
                                                            : ""}
                                                    </td>
                                                    <td className="px-3 py-2 text-right font-semibold tabular-nums">
                                                        {item.qty}
                                                    </td>
                                                    <td className="px-3 py-2 text-right">
                                                        <div className="inline-flex items-center gap-1.5">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setCounts(
                                                                        (
                                                                            prev,
                                                                        ) => ({
                                                                            ...prev,
                                                                            [key]: Math.max(
                                                                                0,
                                                                                (prev[
                                                                                    key
                                                                                ] ??
                                                                                    0) -
                                                                                    1,
                                                                            ),
                                                                        }),
                                                                    )
                                                                }
                                                                className="h-6 w-6 rounded border border-border-subtle text-center text-xs hover:bg-surface-muted"
                                                            >
                                                                -
                                                            </button>
                                                            <span
                                                                className={`min-w-6 text-center font-semibold tabular-nums ${
                                                                    matched
                                                                        ? "text-emerald-700"
                                                                        : "text-amber-700"
                                                                }`}
                                                            >
                                                                {scanned}
                                                            </span>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    setCounts(
                                                                        (
                                                                            prev,
                                                                        ) => ({
                                                                            ...prev,
                                                                            [key]:
                                                                                (prev[
                                                                                    key
                                                                                ] ??
                                                                                    0) +
                                                                                1,
                                                                        }),
                                                                    )
                                                                }
                                                                className="h-6 w-6 rounded border border-border-subtle text-center text-xs hover:bg-surface-muted"
                                                            >
                                                                +
                                                            </button>
                                                            {matched && (
                                                                <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" />
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="flex justify-end gap-2">
                                <button
                                    type="button"
                                    onClick={() => {
                                        setOrder(null);
                                        setScanCode("");
                                        setCounts({});
                                        setFeedback(null);
                                    }}
                                    className={btn.secondary}
                                >
                                    Reset
                                </button>
                                <button
                                    type="button"
                                    disabled={!allMatched || verifying}
                                    onClick={() => void handleVerify()}
                                    className={btn.primary}
                                >
                                    <PackageCheck className="h-3.5 w-3.5" />
                                    {verifying
                                        ? "Menyimpan..."
                                        : "Verifikasi Lolos Scan"}
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
