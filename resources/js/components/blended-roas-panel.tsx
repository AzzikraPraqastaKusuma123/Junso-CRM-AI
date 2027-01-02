import { Plus, RefreshCw, TrendingUp } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { SectionCard, btn } from "@/components/ui";
import { fetchJson } from "@/lib/fetch-json";
import { formatRupiah } from "@/lib/format";

type BlendedSummary = {
    total_gross_revenue: number;
    total_net_payout: number;
    total_ad_spend: number;
    tiktok_ads_spend: number;
    tiktok_ads_roas: number;
    meta_ads_spend: number;
    meta_ads_roas: number;
    shopee_ads_spend: number;
    manual_ads_expense: number;
    blended_roas: number;
    ad_cost_ratio_pct: number;
    net_after_ads: number;
};

type CampaignRow = {
    platform: string;
    campaign_id: string;
    campaign_name: string;
    spend: number;
    impressions: number;
    clicks: number;
    conversions: number;
    attributed_gmv: number;
    roas: number;
};

export function BlendedRoasPanel() {
    const [days, setDays] = useState(30);
    const [loading, setLoading] = useState(false);
    const [syncing, setSyncing] = useState<"tiktok" | "meta" | null>(null);
    const [summary, setSummary] = useState<BlendedSummary | null>(null);
    const [campaigns, setCampaigns] = useState<CampaignRow[]>([]);
    const [tiktokConfigured, setTiktokConfigured] = useState(false);
    const [metaConfigured, setMetaConfigured] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);
    const [showManual, setShowManual] = useState(false);
    const [savingManual, setSavingManual] = useState(false);

    const [manualForm, setManualForm] = useState({
        platform: "tiktok_ads",
        campaign_name: "",
        stat_date: new Date().toISOString().slice(0, 10),
        spend: "",
        attributed_gmv: "",
        conversions: "",
    });

    const loadData = useCallback(async (periodDays: number) => {
        setLoading(true);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                summary?: BlendedSummary;
                campaigns?: CampaignRow[];
                tiktok_ads_configured?: boolean;
                meta_ads_configured?: boolean;
            }>(`/finance/blended-roas?days=${periodDays}`);
            if (!ok) {
                setNotice(error ?? "Gagal memuat ringkasan Blended ROAS.");
                return;
            }
            if (data?.ok) {
                if (data.summary) setSummary(data.summary);
                setCampaigns(
                    Array.isArray(data.campaigns) ? data.campaigns : [],
                );
                setTiktokConfigured(Boolean(data.tiktok_ads_configured));
                setMetaConfigured(Boolean(data.meta_ads_configured));
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        void loadData(days);
    }, [days, loadData]);

    const handleSync = async (platform: "tiktok" | "meta") => {
        const label = platform === "tiktok" ? "TikTok Ads" : "Meta Ads";
        setSyncing(platform);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                message?: string;
            }>(`/finance/${platform}-ads/sync`, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ days }),
            });
            if (!ok) {
                setNotice(error ?? `Gagal menarik ${label}.`);
                return;
            }
            setNotice(String(data?.message || `Sinkron ${label} selesai.`));
            if (data?.ok) {
                await loadData(days);
            }
        } finally {
            setSyncing(null);
        }
    };

    const handleSaveManual = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!manualForm.campaign_name.trim() || savingManual) return;
        setSavingManual(true);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                message?: string;
            }>("/finance/tiktok-ads/manual", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    platform: manualForm.platform,
                    campaign_name: manualForm.campaign_name.trim(),
                    stat_date: manualForm.stat_date,
                    spend: Number(manualForm.spend) || 0,
                    attributed_gmv: Number(manualForm.attributed_gmv) || 0,
                    conversions: Number(manualForm.conversions) || 0,
                }),
            });
            if (!ok) {
                setNotice(error ?? "Gagal menyimpan data iklan manual.");
                return;
            }
            setNotice(String(data?.message || "Data iklan tersimpan."));
            if (data?.ok) {
                setShowManual(false);
                setManualForm({
                    platform: "tiktok_ads",
                    campaign_name: "",
                    stat_date: new Date().toISOString().slice(0, 10),
                    spend: "",
                    attributed_gmv: "",
                    conversions: "",
                });
                await loadData(days);
            }
        } finally {
            setSavingManual(false);
        }
    };

    const platformLabel = (code: string) => {
        if (code === "tiktok_ads") return "TikTok Ads";
        if (code === "meta_ads") return "Meta Ads";
        if (code === "shopee_ads") return "Shopee Ads";
        return code;
    };

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <select
                        value={days}
                        onChange={(e) => setDays(Number(e.target.value))}
                        className="h-9 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px] font-medium"
                    >
                        <option value={7}>7 Hari Terakhir</option>
                        <option value={30}>30 Hari Terakhir</option>
                        <option value={60}>60 Hari Terakhir</option>
                        <option value={90}>90 Hari Terakhir</option>
                    </select>
                </div>
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        disabled={syncing !== null}
                        onClick={() => void handleSync("tiktok")}
                        className={btn.secondary}
                    >
                        <RefreshCw
                            className={`h-3.5 w-3.5 ${syncing === "tiktok" ? "animate-spin" : ""}`}
                        />
                        {syncing === "tiktok"
                            ? "Menarik Data..."
                            : "Tarik Data TikTok Ads"}
                    </button>
                    <button
                        type="button"
                        disabled={syncing !== null}
                        onClick={() => void handleSync("meta")}
                        className={btn.secondary}
                    >
                        <RefreshCw
                            className={`h-3.5 w-3.5 ${syncing === "meta" ? "animate-spin" : ""}`}
                        />
                        {syncing === "meta"
                            ? "Menarik Data..."
                            : "Tarik Data Meta Ads"}
                    </button>
                    <button
                        type="button"
                        onClick={() => setShowManual((v) => !v)}
                        className={btn.primary}
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Catat Iklan Manual
                    </button>
                </div>
            </div>

            {notice && (
                <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 px-4 py-2.5 text-xs text-navy">
                    {notice}
                </div>
            )}

            {showManual && (
                <SectionCard title="Catat Biaya Iklan (TikTok, Meta, atau Shopee Ads)">
                    <form
                        onSubmit={handleSaveManual}
                        className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3"
                    >
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Platform Iklan
                            </label>
                            <select
                                value={manualForm.platform}
                                onChange={(e) =>
                                    setManualForm((f) => ({
                                        ...f,
                                        platform: e.target.value,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                            >
                                <option value="tiktok_ads">
                                    TikTok Ads / GMV Max
                                </option>
                                <option value="meta_ads">Meta Ads</option>
                                <option value="shopee_ads">Shopee Ads</option>
                            </select>
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Nama Kampanye
                            </label>
                            <input
                                type="text"
                                required
                                value={manualForm.campaign_name}
                                onChange={(e) =>
                                    setManualForm((f) => ({
                                        ...f,
                                        campaign_name: e.target.value,
                                    }))
                                }
                                placeholder="GMV Max Facewash Desember"
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Tanggal
                            </label>
                            <input
                                type="date"
                                required
                                value={manualForm.stat_date}
                                onChange={(e) =>
                                    setManualForm((f) => ({
                                        ...f,
                                        stat_date: e.target.value,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Biaya Iklan (Rp)
                            </label>
                            <input
                                type="number"
                                min={0}
                                required
                                value={manualForm.spend}
                                onChange={(e) =>
                                    setManualForm((f) => ({
                                        ...f,
                                        spend: e.target.value,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                GMV Teratribusi (Rp)
                            </label>
                            <input
                                type="number"
                                min={0}
                                value={manualForm.attributed_gmv}
                                onChange={(e) =>
                                    setManualForm((f) => ({
                                        ...f,
                                        attributed_gmv: e.target.value,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Jumlah Konversi / Order
                            </label>
                            <input
                                type="number"
                                min={0}
                                value={manualForm.conversions}
                                onChange={(e) =>
                                    setManualForm((f) => ({
                                        ...f,
                                        conversions: e.target.value,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                            />
                        </div>
                        <div className="flex justify-end gap-2 sm:col-span-2 lg:col-span-3">
                            <button
                                type="button"
                                onClick={() => setShowManual(false)}
                                className={btn.secondary}
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={savingManual}
                                className={btn.primary}
                            >
                                {savingManual
                                    ? "Menyimpan..."
                                    : "Simpan Catatan Iklan"}
                            </button>
                        </div>
                    </form>
                </SectionCard>
            )}

            {summary && (
                <>
                    <div className="grid grid-cols-2 gap-px overflow-hidden rounded-[10px] border border-border-subtle bg-border-subtle xl:grid-cols-4">
                        <div className="bg-surface p-4 sm:px-5">
                            <p className="text-[12px] font-medium text-text-muted">
                                Total Belanja Iklan Gabungan
                            </p>
                            <p className="mt-1 text-[18px] font-semibold text-text-primary tabular-nums sm:text-[19px]">
                                {formatRupiah(summary.total_ad_spend)}
                            </p>
                            <p className="mt-1 text-[12px] text-text-muted tabular-nums">
                                Rasio Iklan {summary.ad_cost_ratio_pct}% dari
                                omzet
                            </p>
                        </div>
                        <div className="bg-surface p-4 sm:px-5">
                            <p className="text-[12px] font-medium text-text-muted">
                                Blended ROAS (MER)
                            </p>
                            <p className="mt-1 text-[18px] font-semibold text-navy tabular-nums sm:text-[19px]">
                                {Number(summary.blended_roas ?? 0).toFixed(2)}x
                            </p>
                            <p className="mt-1 text-[12px] text-text-muted tabular-nums">
                                Omzet{" "}
                                {formatRupiah(summary.total_gross_revenue)}
                            </p>
                        </div>
                        <div className="bg-surface p-4 sm:px-5">
                            <p className="text-[12px] font-medium text-text-muted">
                                TikTok Ads vs Meta Ads
                            </p>
                            <p className="mt-1.5 text-[14.5px] font-semibold text-text-primary tabular-nums">
                                TikTok: {formatRupiah(summary.tiktok_ads_spend)}
                            </p>
                            <p className="mt-0.5 text-[12px] text-text-muted tabular-nums">
                                Meta: {formatRupiah(summary.meta_ads_spend)} ·
                                Shopee: {formatRupiah(summary.shopee_ads_spend)}
                            </p>
                        </div>
                        <div className="bg-surface p-4 sm:px-5">
                            <p className="text-[12px] font-medium text-text-muted">
                                Dana Cair Setelah Iklan
                            </p>
                            <p
                                className={`mt-1 text-[18px] font-semibold tabular-nums sm:text-[19px] ${
                                    summary.net_after_ads >= 0
                                        ? "text-success"
                                        : "text-danger"
                                }`}
                            >
                                {formatRupiah(summary.net_after_ads)}
                            </p>
                            <p className="mt-1 text-[12px] text-text-muted tabular-nums">
                                Net Payout{" "}
                                {formatRupiah(summary.total_net_payout)}
                            </p>
                        </div>
                    </div>

                    <SectionCard
                        title="Rincian Kampanye Iklan Lintas Kanal"
                        subtitle={
                            !tiktokConfigured || !metaConfigured
                                ? `${[!tiktokConfigured ? "TikTok Ads" : null, !metaConfigured ? "Meta Ads" : null].filter(Boolean).join(" dan ")} belum tersambung. Minta Administrator melengkapinya di pengaturan sistem, atau catat manual lewat tombol di atas.`
                                : undefined
                        }
                    >
                        {loading ? (
                            <p className="py-6 text-center text-xs text-text-muted">
                                Memuat ringkasan iklan...
                            </p>
                        ) : campaigns.length === 0 ? (
                            <div className="py-8 text-center text-xs text-text-muted">
                                <TrendingUp className="mx-auto mb-2 h-6 w-6 opacity-40" />
                                Belum ada catatan kampanye iklan pada periode
                                ini.
                            </div>
                        ) : (
                            <div className="overflow-x-auto rounded-xl border border-border-subtle">
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-border-subtle bg-surface-muted/50 text-[11px] text-text-muted">
                                        <tr>
                                            <th className="px-3 py-2">
                                                Platform
                                            </th>
                                            <th className="px-3 py-2">
                                                Kampanye
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                Belanja Iklan
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                GMV Iklan
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                Konversi
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                ROAS
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {campaigns.map((c) => (
                                            <tr
                                                key={`${c.platform}-${c.campaign_id}`}
                                            >
                                                <td className="px-3 py-2 font-semibold text-navy">
                                                    {platformLabel(c.platform)}
                                                </td>
                                                <td className="px-3 py-2 text-text-primary">
                                                    {c.campaign_name}
                                                </td>
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {formatRupiah(c.spend)}
                                                </td>
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {formatRupiah(
                                                        c.attributed_gmv,
                                                    )}
                                                </td>
                                                <td className="px-3 py-2 text-right tabular-nums">
                                                    {c.conversions}
                                                </td>
                                                <td className="px-3 py-2 text-right font-semibold tabular-nums">
                                                    {Number(c.roas ?? 0).toFixed(2)}x
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </SectionCard>
                </>
            )}
        </div>
    );
}
