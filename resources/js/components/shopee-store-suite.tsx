import {
    BarChart3,
    Pencil,
    RefreshCw,
    Save,
    Sparkles,
    Users,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { SectionCard, btn } from "@/components/ui";
import { fetchJson } from "@/lib/fetch-json";
import { formatRupiah } from "@/lib/format";

type ShopeeListing = {
    listing_id: number;
    item_id: string;
    title: string;
    sku: string;
    stock: number;
    is_active: boolean;
};

type ShopeeAnalytics = {
    days: number;
    summary: {
        orders: number;
        units: number;
        cancelled: number;
        cancel_rate_pct: number;
        gmv: number | null;
        net_payout: number | null;
    };
    products: Array<{
        sku: string;
        product_name: string;
        units: number;
        orders: number;
        gmv: number | null;
    }>;
};

type AmsCampaign = {
    campaign_id: string;
    title: string;
    status: string;
    commission_rate: number;
    orders: number;
    start_time: string | null;
    end_time: string | null;
};

export function ShopeeStoreSuite({
    canEditShopee,
}: {
    canEditShopee: boolean;
}) {
    const [subTab, setSubTab] = useState<"editor" | "analytics" | "ams">(
        "editor",
    );
    const [listings, setListings] = useState<ShopeeListing[]>([]);
    const [selectedItemId, setSelectedItemId] = useState<string>("");
    const [itemTitle, setItemTitle] = useState("");
    const [itemDescription, setItemDescription] = useState("");
    const [aiNotes, setAiNotes] = useState("");
    const [busyAi, setBusyAi] = useState(false);
    const [saving, setSaving] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);

    const [days, setDays] = useState(30);
    const [analytics, setAnalytics] = useState<ShopeeAnalytics | null>(null);
    const [diagnosis, setDiagnosis] = useState<{
        diagnosis: string;
        actions: string[];
    } | null>(null);
    const [diagnosing, setDiagnosing] = useState(false);

    const [amsCampaigns, setAmsCampaigns] = useState<AmsCampaign[]>([]);
    const [amsMessage, setAmsMessage] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);

    const loadListings = useCallback(async () => {
        setLoading(true);
        try {
            const { ok, data, error } = await fetchJson<{
                items?: ShopeeListing[];
            }>("/shopee-suite/listings");
            if (!ok) {
                setNotice(error ?? "Gagal memuat daftar produk Shopee.");
                return;
            }
            const items: ShopeeListing[] = Array.isArray(data?.items)
                ? data.items
                : [];
            setListings(items);
            if (items.length > 0 && !selectedItemId) {
                setSelectedItemId(items[0].item_id);
            }
        } finally {
            setLoading(false);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const loadProductDetail = useCallback(async (itemId: string) => {
        if (!itemId) return;
        const { ok, data, error } = await fetchJson<{
            ok?: boolean;
            product?: { item_name?: string; description?: string };
        }>(`/shopee-suite/products/${encodeURIComponent(itemId)}`);
        if (!ok) {
            setNotice(error ?? "Gagal memuat detail produk Shopee.");
            return;
        }
        if (data?.ok && data.product) {
            setItemTitle(String(data.product.item_name ?? ""));
            setItemDescription(String(data.product.description ?? ""));
        }
    }, []);

    const loadAnalytics = useCallback(async (periodDays: number) => {
        setLoading(true);
        try {
            const { ok, data, error } = await fetchJson<
                ShopeeAnalytics & { ok?: boolean }
            >(`/shopee-suite/analytics?days=${periodDays}`);
            if (!ok) {
                setNotice(error ?? "Gagal memuat analitik Shopee.");
                return;
            }
            if (data?.ok) setAnalytics(data);
        } finally {
            setLoading(false);
        }
    }, []);

    const loadAms = useCallback(async () => {
        setLoading(true);
        try {
            const { ok, data, error } = await fetchJson<{
                campaigns?: AmsCampaign[];
                message?: string;
            }>("/shopee-suite/affiliate");
            if (!ok) {
                setAmsMessage(error ?? "Gagal memuat data affiliate Shopee.");
                return;
            }
            setAmsCampaigns(
                Array.isArray(data?.campaigns) ? data.campaigns : [],
            );
            setAmsMessage(data?.message ? String(data.message) : null);
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        if (subTab === "editor") {
            void loadListings();
        } else if (subTab === "analytics") {
            void loadAnalytics(days);
        } else {
            void loadAms();
        }
    }, [subTab, days, loadListings, loadAnalytics, loadAms]);

    useEffect(() => {
        if (selectedItemId && subTab === "editor") {
            void loadProductDetail(selectedItemId);
        }
    }, [selectedItemId, subTab, loadProductDetail]);

    const handleAiCopy = async () => {
        if (!itemTitle.trim() || busyAi) return;
        setBusyAi(true);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                title?: string;
                description?: string;
                message?: string;
            }>("/shopee-suite/products/ai-copy", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    title: itemTitle,
                    description: itemDescription,
                    notes: aiNotes,
                }),
            });
            if (!ok) {
                setNotice(error ?? "Gagal menyusun draf SEO Shopee.");
                return;
            }
            if (data?.ok) {
                if (data.title) setItemTitle(String(data.title));
                if (data.description) {
                    setItemDescription(String(data.description));
                }
                setNotice(
                    "Draf judul dan deskripsi SEO Shopee siap ditinjau sebelum disimpan.",
                );
            } else if (data?.message) {
                setNotice(String(data.message));
            }
        } finally {
            setBusyAi(false);
        }
    };

    const handleSaveProduct = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedItemId || saving) return;
        setSaving(true);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{ message?: string }>(
                `/shopee-suite/products/${encodeURIComponent(selectedItemId)}`,
                {
                    method: "POST",
                    headers: { "Content-Type": "application/json" },
                    body: JSON.stringify({
                        item_name: itemTitle,
                        description: itemDescription,
                    }),
                },
            );
            if (!ok) {
                setNotice(error ?? "Gagal menyimpan produk Shopee.");
                return;
            }
            setNotice(String(data?.message || "Produk Shopee diperbarui."));
        } finally {
            setSaving(false);
        }
    };

    const handleDiagnose = async () => {
        setDiagnosing(true);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                diagnosis?: string;
                actions?: string[];
                message?: string;
            }>("/shopee-suite/analytics/diagnose", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ days }),
            });
            if (!ok) {
                setNotice(error ?? "Gagal menjalankan diagnosa analitik Shopee.");
                return;
            }
            if (data?.ok) {
                setDiagnosis({
                    diagnosis: String(data.diagnosis || ""),
                    actions: Array.isArray(data.actions) ? data.actions : [],
                });
            } else if (data?.message) {
                setNotice(String(data.message));
            }
        } finally {
            setDiagnosing(false);
        }
    };

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex flex-wrap gap-1.5">
                    {(
                        [
                            {
                                key: "editor",
                                label: "Editor Produk Shopee",
                                icon: Pencil,
                            },
                            {
                                key: "analytics",
                                label: "Analisis Performa Shopee",
                                icon: BarChart3,
                            },
                            {
                                key: "ams",
                                label: "Shopee Affiliate (AMS)",
                                icon: Users,
                            },
                        ] as const
                    ).map((t) => {
                        const Icon = t.icon;
                        return (
                            <button
                                key={t.key}
                                type="button"
                                onClick={() => setSubTab(t.key)}
                                className={`inline-flex h-9 items-center gap-1.5 rounded-xl border px-3.5 text-xs font-semibold transition-colors ${
                                    subTab === t.key
                                        ? "border-navy bg-navy text-white"
                                        : "border-border-subtle bg-surface text-text-muted hover:text-text-primary"
                                }`}
                            >
                                <Icon className="h-3.5 w-3.5" />
                                {t.label}
                            </button>
                        );
                    })}
                </div>
            </div>

            {notice && (
                <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 px-4 py-2.5 text-xs text-navy">
                    {notice}
                </div>
            )}

            {subTab === "editor" && (
                <SectionCard title="Editor Judul dan Deskripsi Produk Shopee">
                    {listings.length === 0 ? (
                        <p className="py-6 text-center text-xs text-text-muted">
                            {loading
                                ? "Memuat katalog Shopee..."
                                : "Belum ada produk Shopee yang tertaut di katalog CRM."}
                        </p>
                    ) : (
                        <form
                            onSubmit={handleSaveProduct}
                            className="space-y-3.5"
                        >
                            <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                                        Pilih Produk Shopee
                                    </label>
                                    <select
                                        value={selectedItemId}
                                        onChange={(e) =>
                                            setSelectedItemId(e.target.value)
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                    >
                                        {listings.map((l) => (
                                            <option
                                                key={l.listing_id}
                                                value={l.item_id}
                                            >
                                                {l.sku} — {l.title} (Stok{" "}
                                                {l.stock})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                                        Catatan Bantu Tulis AI (opsional)
                                    </label>
                                    <div className="flex gap-2">
                                        <input
                                            type="text"
                                            value={aiNotes}
                                            onChange={(e) =>
                                                setAiNotes(e.target.value)
                                            }
                                            placeholder="Fokus manfaat, target kulit, promo..."
                                            className="h-9 flex-1 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                        />
                                        <button
                                            type="button"
                                            disabled={busyAi}
                                            onClick={() => void handleAiCopy()}
                                            className={btn.secondary}
                                        >
                                            <Sparkles className="h-3.5 w-3.5" />
                                            {busyAi
                                                ? "Menulis..."
                                                : "Bantu Tulis AI"}
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <div className="mb-1 flex items-center justify-between">
                                    <label className="text-xs font-semibold text-text-primary">
                                        Judul Produk Shopee
                                    </label>
                                    <span className="text-[11px] text-text-muted tabular-nums">
                                        {itemTitle.length}/120 karakter
                                    </span>
                                </div>
                                <input
                                    type="text"
                                    required
                                    maxLength={120}
                                    value={itemTitle}
                                    onChange={(e) =>
                                        setItemTitle(e.target.value)
                                    }
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                />
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-semibold text-text-primary">
                                    Deskripsi Produk Shopee
                                </label>
                                <textarea
                                    rows={7}
                                    required
                                    value={itemDescription}
                                    onChange={(e) =>
                                        setItemDescription(e.target.value)
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-3 text-[14px] sm:text-[13px] leading-relaxed"
                                />
                            </div>

                            {canEditShopee && (
                                <div className="flex justify-end">
                                    <button
                                        type="submit"
                                        disabled={saving}
                                        className={btn.primary}
                                    >
                                        <Save className="h-3.5 w-3.5" />
                                        {saving
                                            ? "Menyimpan..."
                                            : "Simpan ke Shopee"}
                                    </button>
                                </div>
                            )}
                        </form>
                    )}
                </SectionCard>
            )}

            {subTab === "analytics" && (
                <SectionCard
                    title="Analisis Performa Produk Shopee"
                    action={
                        <div className="flex items-center gap-2">
                            <select
                                value={days}
                                onChange={(e) =>
                                    setDays(Number(e.target.value))
                                }
                                className="h-8.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[14px] sm:text-[13px]"
                            >
                                <option value={7}>7 Hari</option>
                                <option value={30}>30 Hari</option>
                                <option value={90}>90 Hari</option>
                            </select>
                            <button
                                type="button"
                                disabled={diagnosing}
                                onClick={() => void handleDiagnose()}
                                className={btn.primary}
                            >
                                <Sparkles className="h-3.5 w-3.5" />
                                {diagnosing
                                    ? "Menganalisis..."
                                    : "Diagnosis AI"}
                            </button>
                        </div>
                    }
                >
                    {analytics && (
                        <div className="space-y-4">
                            <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-4">
                                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                    <p className="text-[11px] text-text-muted">
                                        Pesanan Lunas
                                    </p>
                                    <p className="mt-1 text-lg font-semibold tabular-nums">
                                        {analytics.summary.orders}
                                    </p>
                                </div>
                                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                    <p className="text-[11px] text-text-muted">
                                        Total Pcs Terjual
                                    </p>
                                    <p className="mt-1 text-lg font-semibold tabular-nums">
                                        {analytics.summary.units}
                                    </p>
                                </div>
                                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                    <p className="text-[11px] text-text-muted">
                                        Rasio Batal / Retur
                                    </p>
                                    <p className="mt-1 text-lg font-semibold tabular-nums">
                                        {analytics.summary.cancel_rate_pct}%
                                    </p>
                                </div>
                                {analytics.summary.gmv !== null && (
                                    <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3">
                                        <p className="text-[11px] text-text-muted">
                                            GMV Shopee
                                        </p>
                                        <p className="mt-1 text-lg font-semibold tabular-nums">
                                            {formatRupiah(
                                                analytics.summary.gmv,
                                            )}
                                        </p>
                                    </div>
                                )}
                            </div>

                            {diagnosis && (
                                <div className="rounded-xl border border-indigo-200 bg-indigo-50/50 p-4 text-xs">
                                    <p className="font-semibold text-navy">
                                        Diagnosis AI Shopee
                                    </p>
                                    <p className="mt-1 text-text-primary">
                                        {diagnosis.diagnosis}
                                    </p>
                                    {diagnosis.actions.length > 0 && (
                                        <ul className="mt-2 list-disc space-y-1 pl-4 text-text-secondary">
                                            {diagnosis.actions.map((a, i) => (
                                                <li key={i}>{a}</li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            )}

                            <div className="overflow-x-auto rounded-xl border border-border-subtle">
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-border-subtle bg-surface-muted/50 text-[11px] text-text-muted">
                                        <tr>
                                            <th className="px-3 py-2">SKU</th>
                                            <th className="px-3 py-2">Produk</th>
                                            <th className="px-3 py-2 text-right">
                                                Pesanan
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                Pcs
                                            </th>
                                            {analytics.summary.gmv !== null && (
                                                <th className="px-3 py-2 text-right">
                                                    GMV
                                                </th>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {analytics.products.length === 0 ? (
                                            <tr>
                                                <td
                                                    colSpan={
                                                        analytics.summary
                                                            .gmv !== null
                                                            ? 5
                                                            : 4
                                                    }
                                                    className="px-3 py-6 text-center text-text-muted"
                                                >
                                                    Belum ada penjualan produk
                                                    Shopee pada periode ini.
                                                </td>
                                            </tr>
                                        ) : (
                                            analytics.products.map((p, idx) => (
                                                <tr key={idx}>
                                                    <td className="px-3 py-2 font-mono font-semibold text-navy">
                                                        {p.sku}
                                                    </td>
                                                    <td className="px-3 py-2 text-text-primary">
                                                        {p.product_name}
                                                    </td>
                                                    <td className="px-3 py-2 text-right tabular-nums">
                                                        {p.orders}
                                                    </td>
                                                    <td className="px-3 py-2 text-right font-semibold tabular-nums">
                                                        {p.units}
                                                    </td>
                                                    {analytics.summary.gmv !==
                                                        null && (
                                                        <td className="px-3 py-2 text-right font-semibold tabular-nums">
                                                            {formatRupiah(
                                                                p.gmv ?? 0,
                                                            )}
                                                        </td>
                                                    )}
                                                </tr>
                                            ))
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}
                </SectionCard>
            )}

            {subTab === "ams" && (
                <SectionCard
                    title="Shopee Affiliate Marketing Solution (AMS)"
                    action={
                        <button
                            type="button"
                            disabled={loading}
                            onClick={() => void loadAms()}
                            className={btn.secondary}
                        >
                            <RefreshCw
                                className={`h-3.5 w-3.5 ${loading ? "animate-spin" : ""}`}
                            />
                            Muat Ulang
                        </button>
                    }
                >
                    {amsMessage && amsCampaigns.length === 0 && (
                        <p className="py-5 text-center text-xs text-text-muted">
                            {amsMessage}
                        </p>
                    )}
                    {amsCampaigns.length > 0 && (
                        <div className="overflow-x-auto rounded-xl border border-border-subtle">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-border-subtle bg-surface-muted/50 text-[11px] text-text-muted">
                                    <tr>
                                        <th className="px-3 py-2">Kampanye</th>
                                        <th className="px-3 py-2">Status</th>
                                        <th className="px-3 py-2 text-right">
                                            Komisi
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Pesanan
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {amsCampaigns.map((c) => (
                                        <tr key={c.campaign_id}>
                                            <td className="px-3 py-2 font-semibold text-text-primary">
                                                {c.title}
                                            </td>
                                            <td className="px-3 py-2 text-text-muted">
                                                {c.status}
                                            </td>
                                            <td className="px-3 py-2 text-right font-semibold tabular-nums">
                                                {c.commission_rate}%
                                            </td>
                                            <td className="px-3 py-2 text-right tabular-nums">
                                                {c.orders}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </SectionCard>
            )}
        </div>
    );
}
