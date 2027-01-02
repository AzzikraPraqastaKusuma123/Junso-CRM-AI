import {
    Check,
    Copy,
    ExternalLink,
    Gift,
    Play,
    Plus,
    Power,
    Trash2,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { SectionCard, btn } from "@/components/ui";
import { fetchJson } from "@/lib/fetch-json";
import { formatDateTime } from "@/lib/format";

type CampaignRow = {
    id: number;
    name: string;
    trigger_type: string;
    min_days_since_order: number;
    max_days_since_order: number | null;
    voucher_code: string | null;
    discount_label: string | null;
    message_template: string;
    channel: string;
    is_active: boolean;
    sent_count: number;
    last_run_at: string | null;
};

type ClaimRow = {
    id: number;
    claim_code: string;
    order_number: string;
    channel_code: string;
    buyer_name: string;
    phone_normalized: string;
    points_awarded: number;
    voucher_code: string;
    claimed_at: string | null;
};

export function RetentionLoyaltyPanel({ canManage }: { canManage: boolean }) {
    const [claimUrl, setClaimUrl] = useState("/klaim-poin");
    const [campaigns, setCampaigns] = useState<CampaignRow[]>([]);
    const [claims, setClaims] = useState<ClaimRow[]>([]);
    const [copied, setCopied] = useState(false);
    const [showCreate, setShowCreate] = useState(false);
    const [saving, setSaving] = useState(false);
    const [busyId, setBusyId] = useState<number | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const [form, setForm] = useState({
        name: "",
        trigger_type: "repurchase_30d",
        min_days_since_order: 30,
        max_days_since_order: 60,
        voucher_code: "JUNSOREP10",
        discount_label: "diskon 10% repeat order",
        message_template:
            "Halo Kak {nama}, skincare JUNSO Kakak mungkin sudah hampir habis. Gunakan kode {voucher} untuk {diskon} di website junso.id atau klaim poin di {link}",
    });

    const loadData = useCallback(async () => {
        const { ok, data, error } = await fetchJson<{
            ok?: boolean;
            claim_public_url?: string;
            campaigns?: CampaignRow[];
            claims?: ClaimRow[];
            message?: string;
        }>("/customers/retention");
        if (!ok) {
            setNotice(error ?? "Gagal memuat data retensi pelanggan.");
            return;
        }
        if (data?.ok) {
            if (data.claim_public_url) {
                setClaimUrl(String(data.claim_public_url));
            }
            setCampaigns(Array.isArray(data.campaigns) ? data.campaigns : []);
            setClaims(Array.isArray(data.claims) ? data.claims : []);
        }
    }, []);

    useEffect(() => {
        void loadData();
    }, [loadData]);

    const copyClaimUrl = async () => {
        try {
            await navigator.clipboard.writeText(claimUrl);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            setNotice("Gagal menyalin tautan ke clipboard.");
        }
    };

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!form.name.trim() || saving) return;
        setSaving(true);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                message?: string;
            }>("/customers/retention/campaigns", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify(form),
            });
            if (!ok) {
                setNotice(error ?? "Gagal menyimpan kampanye retensi.");
                return;
            }
            setNotice(String(data?.message || "Kampanye retensi disimpan."));
            if (data?.ok) {
                setShowCreate(false);
                setForm((f) => ({ ...f, name: "" }));
                await loadData();
            }
        } finally {
            setSaving(false);
        }
    };

    const handleRun = async (id: number, dryRun: boolean) => {
        if (
            !dryRun &&
            !window.confirm(
                "Kirim broadcast WhatsApp ke seluruh target pelanggan pada kampanye retensi ini sekarang?",
            )
        ) {
            return;
        }
        setBusyId(id);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{
                message?: string;
            }>(`/customers/retention/campaigns/${id}/run`, {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ dry_run: dryRun }),
            });
            if (!ok) {
                setNotice(error ?? "Gagal menjalankan kampanye retensi.");
                return;
            }
            setNotice(String(data?.message || "Selesai."));
            await loadData();
        } finally {
            setBusyId(null);
        }
    };

    const handleToggle = async (id: number) => {
        setBusyId(id);
        setNotice(null);
        try {
            const { ok, error } = await fetchJson(
                `/customers/retention/campaigns/${id}/toggle`,
                { method: "PATCH" },
            );
            if (!ok) {
                setNotice(error ?? "Gagal mengubah status kampanye.");
                return;
            }
            await loadData();
        } finally {
            setBusyId(null);
        }
    };

    const handleDelete = async (id: number) => {
        if (!confirm("Hapus kampanye retensi ini?")) return;
        setBusyId(id);
        setNotice(null);
        try {
            const { ok, error } = await fetchJson(
                `/customers/retention/campaigns/${id}`,
                { method: "DELETE" },
            );
            if (!ok) {
                setNotice(error ?? "Gagal menghapus kampanye.");
                return;
            }
            await loadData();
        } finally {
            setBusyId(null);
        }
    };

    return (
        <div className="space-y-4">
            <SectionCard
                title="Halaman Publik Klaim Poin dan Voucher Repeat Order"
                action={
                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            onClick={() => void copyClaimUrl()}
                            className={btn.secondary}
                        >
                            {copied ? (
                                <Check className="h-3.5 w-3.5 text-emerald-600" />
                            ) : (
                                <Copy className="h-3.5 w-3.5" />
                            )}
                            {copied ? "Tersalin" : "Salin Tautan QR"}
                        </button>
                        <a
                            href={claimUrl}
                            target="_blank"
                            rel="noreferrer"
                            className={btn.primary}
                        >
                            <ExternalLink className="h-3.5 w-3.5" />
                            Buka Halaman Klaim
                        </a>
                    </div>
                }
            >
                <div className="space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border-subtle bg-surface-muted/40 px-3.5 py-2.5 text-xs">
                        <div className="flex items-center gap-2">
                            <Gift className="h-4 w-4 text-navy" />
                            <span className="font-mono font-semibold text-navy">
                                {claimUrl}
                            </span>
                        </div>
                        <span className="text-[11px] text-text-muted">
                            Cetak di kartu ucapan paket Shopee dan TikTok Shop
                            untuk mengumpulkan nomor WA dan repeat order ke
                            junso.id
                        </span>
                    </div>

                    {claims.length > 0 && (
                        <div className="overflow-x-auto rounded-xl border border-border-subtle">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-border-subtle bg-surface-muted/50 text-[11px] text-text-muted">
                                    <tr>
                                        <th className="px-3 py-2">Pelanggan</th>
                                        <th className="px-3 py-2">Pesanan</th>
                                        <th className="px-3 py-2">Poin</th>
                                        <th className="px-3 py-2">Voucher</th>
                                        <th className="px-3 py-2">Waktu</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {claims.slice(0, 12).map((cl) => (
                                        <tr key={cl.id}>
                                            <td className="px-3 py-2">
                                                <p className="font-semibold text-text-primary">
                                                    {cl.buyer_name}
                                                </p>
                                                <p className="font-mono text-[10.5px] text-text-muted">
                                                    {cl.phone_normalized}
                                                </p>
                                            </td>
                                            <td className="px-3 py-2 font-mono text-navy">
                                                {cl.order_number}
                                            </td>
                                            <td className="px-3 py-2 font-semibold text-emerald-700 tabular-nums">
                                                +{cl.points_awarded}
                                            </td>
                                            <td className="px-3 py-2 font-mono font-semibold">
                                                {cl.voucher_code}
                                            </td>
                                            <td className="px-3 py-2 text-[11px] text-text-muted">
                                                {cl.claimed_at
                                                    ? formatDateTime(
                                                          cl.claimed_at,
                                                      )
                                                    : "-"}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </SectionCard>

            <SectionCard
                title="Automasi Retensi Pelanggan (RFM Win-Back dan Repeat Order)"
                action={
                    canManage ? (
                        <button
                            type="button"
                            onClick={() => setShowCreate((v) => !v)}
                            className={btn.primary}
                        >
                            <Plus className="h-3.5 w-3.5" />
                            Buat Kampanye Retensi
                        </button>
                    ) : undefined
                }
            >
                <div className="space-y-3">
                    {notice && (
                        <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 px-3.5 py-2.5 text-xs text-navy">
                            {notice}
                        </div>
                    )}

                    {showCreate && canManage && (
                        <form
                            onSubmit={handleCreate}
                            className="grid grid-cols-1 gap-3 rounded-xl border border-border-subtle bg-surface-muted/40 p-4 sm:grid-cols-2"
                        >
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Nama Kampanye
                                </label>
                                <input
                                    type="text"
                                    required
                                    value={form.name}
                                    onChange={(e) =>
                                        setForm((f) => ({
                                            ...f,
                                            name: e.target.value,
                                        }))
                                    }
                                    placeholder="Pengingat Restock 30 Hari"
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                />
                            </div>
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Segmen Pemicu
                                </label>
                                <select
                                    value={form.trigger_type}
                                    onChange={(e) =>
                                        setForm((f) => ({
                                            ...f,
                                            trigger_type: e.target.value,
                                        }))
                                    }
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                >
                                    <option value="repurchase_30d">
                                        Repeat Order 30 Hari
                                    </option>
                                    <option value="at_risk_45d">
                                        Win-Back Berisiko Pindah (45+ Hari)
                                    </option>
                                    <option value="vip_reward">
                                        Apresiasi Pelanggan VIP dan Loyal
                                    </option>
                                </select>
                            </div>
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Minimal Hari
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        value={form.min_days_since_order}
                                        onChange={(e) =>
                                            setForm((f) => ({
                                                ...f,
                                                min_days_since_order:
                                                    Number(e.target.value) || 0,
                                            }))
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Maksimal Hari
                                    </label>
                                    <input
                                        type="number"
                                        min={1}
                                        value={form.max_days_since_order}
                                        onChange={(e) =>
                                            setForm((f) => ({
                                                ...f,
                                                max_days_since_order:
                                                    Number(e.target.value) ||
                                                    60,
                                            }))
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Kode Voucher
                                    </label>
                                    <input
                                        type="text"
                                        value={form.voucher_code}
                                        onChange={(e) =>
                                            setForm((f) => ({
                                                ...f,
                                                voucher_code: e.target.value,
                                            }))
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Label Diskon
                                    </label>
                                    <input
                                        type="text"
                                        value={form.discount_label}
                                        onChange={(e) =>
                                            setForm((f) => ({
                                                ...f,
                                                discount_label: e.target.value,
                                            }))
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                            </div>
                            <div className="sm:col-span-2">
                                <label className="mb-1 block text-xs font-semibold">
                                    Template Pesan WhatsApp (variabel: {"{nama}"}
                                    , {"{voucher}"}, {"{diskon}"}, {"{link}"})
                                </label>
                                <textarea
                                    rows={3}
                                    required
                                    value={form.message_template}
                                    onChange={(e) =>
                                        setForm((f) => ({
                                            ...f,
                                            message_template: e.target.value,
                                        }))
                                    }
                                    className="w-full rounded-lg border border-border-subtle bg-surface p-2.5 text-[14px] sm:text-[13px]"
                                />
                            </div>
                            <div className="flex justify-end gap-2 sm:col-span-2">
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
                                    {saving
                                        ? "Menyimpan..."
                                        : "Simpan Kampanye"}
                                </button>
                            </div>
                        </form>
                    )}

                    {campaigns.length === 0 ? (
                        <p className="py-5 text-center text-xs text-text-muted">
                            Belum ada kampanye retensi otomatis. Buat satu
                            kampanye untuk menyapa pelanggan 30 sampai 45 hari
                            setelah transaksi.
                        </p>
                    ) : (
                        <div className="space-y-2.5">
                            {campaigns.map((c) => (
                                <div
                                    key={c.id}
                                    className="flex flex-col justify-between gap-3 rounded-xl border border-border-subtle bg-surface p-3.5 sm:flex-row sm:items-center"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <p className="text-xs font-semibold text-text-primary">
                                                {c.name}
                                            </p>
                                            <span
                                                className={`rounded-md px-2 py-0.5 text-[10.5px] font-semibold ${
                                                    c.is_active
                                                        ? "bg-emerald-50 text-emerald-700"
                                                        : "bg-slate-100 text-slate-600"
                                                }`}
                                            >
                                                {c.is_active
                                                    ? "Aktif"
                                                    : "Nonaktif"}
                                            </span>
                                            {c.voucher_code && (
                                                <span className="rounded-md bg-surface-muted px-2 py-0.5 font-mono text-[10.5px] text-navy">
                                                    {c.voucher_code}
                                                </span>
                                            )}
                                        </div>
                                        <p className="mt-1 text-[11px] text-text-muted">
                                            Rentang {c.min_days_since_order}
                                            {c.max_days_since_order
                                                ? `–${c.max_days_since_order}`
                                                : "+"}
                                            {" hari · "}
                                            {c.sent_count} terkirim
                                            {c.last_run_at
                                                ? ` · Terakhir ${formatDateTime(c.last_run_at)}`
                                                : ""}
                                        </p>
                                    </div>
                                    {canManage && (
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <button
                                                type="button"
                                                disabled={busyId === c.id}
                                                onClick={() =>
                                                    void handleRun(c.id, true)
                                                }
                                                className={btn.secondary}
                                            >
                                                Cek Target
                                            </button>
                                            <button
                                                type="button"
                                                disabled={busyId === c.id}
                                                onClick={() =>
                                                    void handleRun(c.id, false)
                                                }
                                                className={btn.primary}
                                            >
                                                <Play className="h-3 w-3" />
                                                Jalankan
                                            </button>
                                            <button
                                                type="button"
                                                disabled={busyId === c.id}
                                                onClick={() =>
                                                    void handleToggle(c.id)
                                                }
                                                className={btn.secondary}
                                                title="Aktifkan atau nonaktifkan"
                                                aria-label={`Ubah status aktif kampanye ${c.name}`}
                                            >
                                                <Power className="h-3.5 w-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                disabled={busyId === c.id}
                                                onClick={() =>
                                                    void handleDelete(c.id)
                                                }
                                                className="inline-flex h-9 w-9 items-center justify-center rounded-xl border border-rose-200 text-rose-600 hover:bg-rose-50"
                                                title="Hapus kampanye"
                                                aria-label={`Hapus kampanye ${c.name}`}
                                            >
                                                <Trash2 className="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </SectionCard>
        </div>
    );
}
