import {
    CheckCircle2,
    PackagePlus,
    Plus,
    RefreshCw,
    RotateCcw,
    Trash2,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { SectionCard, btn } from "@/components/ui";
import { fetchJson } from "@/lib/fetch-json";
import { formatDateTime, formatRupiah } from "@/lib/format";

type ReturnItem = {
    id: number;
    channel_code: string;
    order_number: string;
    sku: string | null;
    product_name: string;
    qty: number;
    condition: string;
    disposition: "pending" | "restocked" | "write_off" | string;
    unit_cost_hpp: number | null;
    loss_amount: number | null;
    notes: string | null;
    inspector_name: string | null;
    inspected_at: string | null;
    created_at: string | null;
};

type ReturnSummary = {
    pending: number;
    restocked: number;
    write_off: number;
    total_loss: number | null;
};

export function ReturnInspectionPanel({
    products,
    onMutated,
}: {
    products: Array<{ id: number; sku: string; name: string }>;
    onMutated?: () => void;
}) {
    const [disposition, setDisposition] = useState("all");
    const [loading, setLoading] = useState(false);
    const [syncingShopee, setSyncingShopee] = useState(false);
    const [items, setItems] = useState<ReturnItem[]>([]);
    const [summary, setSummary] = useState<ReturnSummary>({
        pending: 0,
        restocked: 0,
        write_off: 0,
        total_loss: null,
    });
    const [feedback, setFeedback] = useState<string | null>(null);
    const [showCreate, setShowCreate] = useState(false);
    const [saving, setSaving] = useState(false);
    const [decidingId, setDecidingId] = useState<number | null>(null);

    const [form, setForm] = useState({
        channel_code: "tiktok",
        order_number: "",
        master_sku_id: "",
        product_name: "",
        qty: 1,
        notes: "",
    });

    const loadData = useCallback(async (filterDisp: string) => {
        setLoading(true);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                items?: ReturnItem[];
                summary?: ReturnSummary;
            }>(`/qc/returns?disposition=${encodeURIComponent(filterDisp)}`);
            if (!ok) {
                setFeedback(error ?? "Gagal memuat data inspeksi retur.");
                return;
            }
            if (data?.ok) {
                setItems(Array.isArray(data.items) ? data.items : []);
                if (data.summary) setSummary(data.summary);
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        void loadData(disposition);
    }, [disposition, loadData]);

    const handleSyncShopee = async () => {
        setSyncingShopee(true);
        setFeedback(null);
        try {
            const { ok, data, error } = await fetchJson<{ message?: string }>(
                "/qc/returns/sync-shopee",
                {
                    method: "POST",
                    headers: { "Content-Type": "application/json" },
                    body: JSON.stringify({ days: 30 }),
                },
            );
            if (!ok) {
                setFeedback(error ?? "Gagal menarik daftar retur Shopee.");
                return;
            }
            setFeedback(String(data?.message || "Sinkron retur Shopee selesai."));
            await loadData(disposition);
            onMutated?.();
        } finally {
            setSyncingShopee(false);
        }
    };

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!form.order_number.trim() || !form.product_name.trim() || saving) {
            return;
        }
        setSaving(true);
        setFeedback(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                message?: string;
            }>("/qc/returns", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    ...form,
                    master_sku_id: form.master_sku_id
                        ? Number(form.master_sku_id)
                        : null,
                    qty: Number(form.qty) || 1,
                }),
            });
            if (!ok) {
                setFeedback(error ?? "Gagal mencatat retur fisik.");
                return;
            }
            setFeedback(String(data?.message || "Retur dicatat."));
            if (data?.ok) {
                setShowCreate(false);
                setForm({
                    channel_code: "tiktok",
                    order_number: "",
                    master_sku_id: "",
                    product_name: "",
                    qty: 1,
                    notes: "",
                });
                await loadData(disposition);
            }
        } finally {
            setSaving(false);
        }
    };

    const handleDecide = async (
        item: ReturnItem,
        condition: "good" | "damaged" | "expired",
        nextDisp: "restocked" | "write_off",
    ) => {
        if (
            nextDisp === "write_off" &&
            !window.confirm(
                `Tandai retur SKU ${item.sku} (${item.qty} pcs) sebagai Rusak / Write-Off? Barang tidak akan dikembalikan ke stok jual.`,
            )
        ) {
            return;
        }
        setDecidingId(item.id);
        setFeedback(null);
        try {
            const { ok, data, error } = await fetchJson<{ message?: string }>(
                `/qc/returns/${item.id}/decide`,
                {
                    method: "POST",
                    headers: { "Content-Type": "application/json" },
                    body: JSON.stringify({
                        condition,
                        disposition: nextDisp,
                    }),
                },
            );
            if (!ok) {
                setFeedback(error ?? "Gagal menyimpan keputusan inspeksi.");
                return;
            }
            setFeedback(String(data?.message || "Keputusan inspeksi disimpan."));
            await loadData(disposition);
            onMutated?.();
        } finally {
            setDecidingId(null);
        }
    };

    return (
        <SectionCard
            title="Inspeksi Retur Fisik Gudang (Restock dan Write-Off)"
            action={
                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        disabled={syncingShopee}
                        onClick={() => void handleSyncShopee()}
                        className={btn.secondary}
                    >
                        <RotateCcw
                            className={`h-3.5 w-3.5 ${syncingShopee ? "animate-spin" : ""}`}
                        />
                        {syncingShopee
                            ? "Menarik Retur..."
                            : "Tarik Retur Shopee"}
                    </button>
                    <button
                        type="button"
                        onClick={() => setShowCreate((v) => !v)}
                        className={btn.primary}
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Catat Retur Fisik
                    </button>
                </div>
            }
        >
            <div className="space-y-3.5">
                <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                    <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                        <p className="text-[11px] font-medium text-text-muted">
                            Menunggu Cek Gudang
                        </p>
                        <p className="mt-1 text-lg font-semibold text-amber-700 tabular-nums">
                            {summary.pending}
                        </p>
                    </div>
                    <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                        <p className="text-[11px] font-medium text-text-muted">
                            Layak Jual (Restock)
                        </p>
                        <p className="mt-1 text-lg font-semibold text-emerald-700 tabular-nums">
                            {summary.restocked}
                        </p>
                    </div>
                    <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                        <p className="text-[11px] font-medium text-text-muted">
                            Rusak / Write-Off
                        </p>
                        <p className="mt-1 text-lg font-semibold text-rose-700 tabular-nums">
                            {summary.write_off}
                        </p>
                    </div>
                    {summary.total_loss !== null ? (
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                            <p className="text-[11px] font-medium text-text-muted">
                                Total Kerugian HPP
                            </p>
                            <p className="mt-1 text-lg font-semibold text-text-primary tabular-nums">
                                {formatRupiah(summary.total_loss)}
                            </p>
                        </div>
                    ) : (
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                            <p className="text-[11px] font-medium text-text-muted">
                                Total Tercatat
                            </p>
                            <p className="mt-1 text-lg font-semibold text-text-primary tabular-nums">
                                {summary.pending +
                                    summary.restocked +
                                    summary.write_off}
                            </p>
                        </div>
                    )}
                </div>

                {feedback && (
                    <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 px-3.5 py-2.5 text-xs text-navy">
                        {feedback}
                    </div>
                )}

                {showCreate && (
                    <form
                        onSubmit={handleCreate}
                        className="grid grid-cols-1 gap-3 rounded-xl border border-border-subtle bg-surface-muted/40 p-4 sm:grid-cols-2 lg:grid-cols-3"
                    >
                        <div>
                            <label className="mb-1 block text-[11px] font-semibold text-text-secondary">
                                Kanal
                            </label>
                            <select
                                value={form.channel_code}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        channel_code: e.target.value,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px]"
                            >
                                <option value="tiktok">TikTok Shop</option>
                                <option value="shopee">Shopee</option>
                                <option value="web_junso">
                                    Website junso.id
                                </option>
                                <option value="offline_event">
                                    Event Offline
                                </option>
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-semibold text-text-secondary">
                                Nomor Pesanan
                            </label>
                            <input
                                type="text"
                                required
                                value={form.order_number}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        order_number: e.target.value,
                                    }))
                                }
                                placeholder="Contoh: TT-2026122301"
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-semibold text-text-secondary">
                                Master SKU (opsional)
                            </label>
                            <select
                                value={form.master_sku_id}
                                onChange={(e) => {
                                    const chosen = products.find(
                                        (p) =>
                                            String(p.id) === e.target.value,
                                    );
                                    setForm((f) => ({
                                        ...f,
                                        master_sku_id: e.target.value,
                                        product_name:
                                            chosen?.name || f.product_name,
                                    }));
                                }}
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-xs"
                            >
                                <option value="">Pilih SKU Gudang...</option>
                                {products.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.sku} — {p.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-semibold text-text-secondary">
                                Nama Produk
                            </label>
                            <input
                                type="text"
                                required
                                value={form.product_name}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        product_name: e.target.value,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-semibold text-text-secondary">
                                Jumlah (pcs)
                            </label>
                            <input
                                type="number"
                                min={1}
                                value={form.qty}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        qty: Number(e.target.value) || 1,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-[11px] font-semibold text-text-secondary">
                                Catatan Kondisi Awal
                            </label>
                            <input
                                type="text"
                                value={form.notes}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        notes: e.target.value,
                                    }))
                                }
                                placeholder="Segel utuh / dus penyok..."
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div className="flex justify-end gap-2 sm:col-span-2 lg:col-span-3">
                            <button
                                type="button"
                                onClick={() => setShowCreate(false)}
                                className={btn.secondary}
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={saving}
                                className={btn.primary}
                            >
                                {saving ? "Menyimpan..." : "Simpan Antrean"}
                            </button>
                        </div>
                    </form>
                )}

                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap gap-1.5">
                        {[
                            { key: "all", label: "Semua" },
                            { key: "pending", label: "Menunggu Cek" },
                            { key: "restocked", label: "Restock" },
                            { key: "write_off", label: "Write-Off" },
                        ].map((f) => (
                            <button
                                key={f.key}
                                type="button"
                                onClick={() => setDisposition(f.key)}
                                className={`rounded-lg border px-2.5 py-1 text-xs font-medium ${
                                    disposition === f.key
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                                }`}
                            >
                                {f.label}
                            </button>
                        ))}
                    </div>
                    <button
                        type="button"
                        disabled={loading}
                        onClick={() => void loadData(disposition)}
                        className="inline-flex items-center gap-1 text-xs font-medium text-text-muted hover:text-navy"
                    >
                        <RefreshCw
                            className={`h-3.5 w-3.5 ${loading ? "animate-spin" : ""}`}
                        />
                        Muat ulang
                    </button>
                </div>

                {items.length === 0 ? (
                    <p className="py-6 text-center text-xs text-text-muted">
                        Belum ada data inspeksi retur fisik pada filter ini.
                    </p>
                ) : (
                    <div className="overflow-x-auto rounded-xl border border-border-subtle">
                        <table className="w-full text-left text-xs">
                            <thead className="border-b border-border-subtle bg-surface-muted/50 text-[11px] text-text-muted">
                                <tr>
                                    <th className="px-3 py-2">Pesanan</th>
                                    <th className="px-3 py-2">Produk</th>
                                    <th className="px-3 py-2 text-right">
                                        Qty
                                    </th>
                                    <th className="px-3 py-2">Status</th>
                                    {summary.total_loss !== null && (
                                        <th className="px-3 py-2 text-right">
                                            Kerugian HPP
                                        </th>
                                    )}
                                    <th className="px-3 py-2 text-right">
                                        Keputusan Gudang
                                    </th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {items.map((r) => (
                                    <tr key={r.id}>
                                        <td className="px-3 py-2.5">
                                            <p className="font-mono font-semibold text-navy">
                                                {r.order_number}
                                            </p>
                                            <p className="text-[10.5px] text-text-muted uppercase">
                                                {r.channel_code}
                                            </p>
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <p className="font-medium text-text-primary">
                                                {r.product_name}
                                            </p>
                                            {r.sku && (
                                                <p className="font-mono text-[10.5px] text-text-muted">
                                                    {r.sku}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-3 py-2.5 text-right font-semibold tabular-nums">
                                            {r.qty}
                                        </td>
                                        <td className="px-3 py-2.5">
                                            <span
                                                className={`inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold ${
                                                    r.disposition === "restocked"
                                                        ? "bg-emerald-50 text-emerald-700"
                                                        : r.disposition ===
                                                            "write_off"
                                                          ? "bg-rose-50 text-rose-700"
                                                          : "bg-amber-50 text-amber-800"
                                                }`}
                                            >
                                                {r.disposition === "restocked"
                                                    ? "Restock ke Stok"
                                                    : r.disposition ===
                                                        "write_off"
                                                      ? "Rusak (Write-Off)"
                                                      : "Menunggu Inspeksi"}
                                            </span>
                                            {r.inspected_at && (
                                                <p className="mt-0.5 text-[10px] text-text-muted">
                                                    {r.inspector_name || "Tim"}{" "}
                                                    ·{" "}
                                                    {formatDateTime(
                                                        r.inspected_at,
                                                    )}
                                                </p>
                                            )}
                                        </td>
                                        {summary.total_loss !== null && (
                                            <td className="px-3 py-2.5 text-right font-semibold tabular-nums">
                                                {r.loss_amount &&
                                                r.loss_amount > 0
                                                    ? formatRupiah(
                                                          r.loss_amount,
                                                      )
                                                    : "—"}
                                            </td>
                                        )}
                                        <td className="px-3 py-2.5 text-right">
                                            {r.disposition === "pending" ? (
                                                <div className="inline-flex flex-wrap justify-end gap-1.5">
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            decidingId === r.id
                                                        }
                                                        onClick={() =>
                                                            void handleDecide(
                                                                r,
                                                                "good",
                                                                "restocked",
                                                            )
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg bg-emerald-700 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-emerald-800 disabled:opacity-60"
                                                    >
                                                        <PackagePlus className="h-3 w-3" />
                                                        Layak Jual
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            decidingId === r.id
                                                        }
                                                        onClick={() =>
                                                            void handleDecide(
                                                                r,
                                                                "damaged",
                                                                "write_off",
                                                            )
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1 text-[11px] font-semibold text-rose-700 hover:bg-rose-100 disabled:opacity-60"
                                                    >
                                                        <Trash2 className="h-3 w-3" />
                                                        Write-Off
                                                    </button>
                                                </div>
                                            ) : (
                                                <span className="inline-flex items-center gap-1 text-[11px] text-text-muted">
                                                    <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" />
                                                    Selesai
                                                </span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </SectionCard>
    );
}
