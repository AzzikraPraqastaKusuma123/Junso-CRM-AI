import { Award, Plus, Target, Trash2 } from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import { SectionCard, btn } from "@/components/ui";
import { fetchJson } from "@/lib/fetch-json";
import { formatRupiah } from "@/lib/format";

type ChannelTargetRow = {
    id: number;
    scope_type: string;
    scope_key: string;
    scope_label: string;
    actual_orders: number;
    target_units: number;
    actual_units: number;
    unit_progress_pct: number;
    target_gmv: number | null;
    actual_gmv: number | null;
    gmv_progress_pct: number | null;
};

type HostTargetRow = {
    id: number;
    scope_key: string;
    scope_label: string;
    sessions_count: number;
    target_units: number;
    actual_units: number;
    unit_progress_pct: number;
    target_gmv: number | null;
    actual_gmv: number | null;
    gmv_progress_pct: number | null;
    commission_percent: number;
    bonus_per_unit: number | null;
    min_achievement_pct: number;
    eligible_bonus: boolean;
    estimated_bonus: number | null;
};

type DetectedHost = {
    host_name: string;
    sessions: number;
    units: number;
    gmv: number | null;
};

export function SalesTargetPanel({
    canManage,
    canViewFinancials,
}: {
    canManage: boolean;
    canViewFinancials: boolean;
}) {
    const [month, setMonth] = useState(() =>
        new Date().toISOString().slice(0, 7),
    );
    const [loading, setLoading] = useState(false);
    const [channelTargets, setChannelTargets] = useState<ChannelTargetRow[]>(
        [],
    );
    const [hostTargets, setHostTargets] = useState<HostTargetRow[]>([]);
    const [detectedHosts, setDetectedHosts] = useState<DetectedHost[]>([]);
    const [totalHostBonus, setTotalHostBonus] = useState<number | null>(null);
    const [showForm, setShowForm] = useState(false);
    const [saving, setSaving] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);

    const [form, setForm] = useState({
        scope_type: "channel" as "channel" | "host",
        scope_key: "all",
        scope_label: "Semua Kanal JUNSO",
        target_units: "500",
        target_gmv: "",
        commission_percent: "1.5",
        bonus_per_unit: "0",
        min_achievement_pct: "80",
    });
    const [deletingId, setDeletingId] = useState<number | null>(null);

    const loadData = useCallback(async (ym: string) => {
        setLoading(true);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                channel_targets?: ChannelTargetRow[];
                host_targets?: HostTargetRow[];
                detected_hosts?: DetectedHost[];
                total_host_bonus?: number | null;
            }>(`/sales-targets?month=${encodeURIComponent(ym)}`);
            if (!ok) {
                setNotice(error ?? "Gagal memuat data target penjualan.");
                return;
            }
            if (data?.ok) {
                setChannelTargets(
                    Array.isArray(data.channel_targets)
                        ? data.channel_targets
                        : [],
                );
                setHostTargets(
                    Array.isArray(data.host_targets) ? data.host_targets : [],
                );
                setDetectedHosts(
                    Array.isArray(data.detected_hosts)
                        ? data.detected_hosts
                        : [],
                );
                setTotalHostBonus(
                    typeof data.total_host_bonus === "number"
                        ? data.total_host_bonus
                        : null,
                );
            }
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        void loadData(month);
    }, [month, loadData]);

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!form.scope_key.trim() || !form.scope_label.trim() || saving) {
            return;
        }
        setSaving(true);
        setNotice(null);
        try {
            const { ok, data, error } = await fetchJson<{
                ok?: boolean;
                message?: string;
            }>("/sales-targets", {
                method: "POST",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    period_month: month,
                    scope_type: form.scope_type,
                    scope_key: form.scope_key.trim(),
                    scope_label: form.scope_label.trim(),
                    target_units: Number(form.target_units) || 0,
                    target_gmv: canViewFinancials
                        ? Number(form.target_gmv) || 0
                        : 0,
                    commission_percent:
                        form.scope_type === "host"
                            ? Number(form.commission_percent) || 0
                            : 0,
                    bonus_per_unit:
                        form.scope_type === "host" && canViewFinancials
                            ? Number(form.bonus_per_unit) || 0
                            : 0,
                    min_achievement_pct:
                        Number(form.min_achievement_pct) || 80,
                }),
            });
            if (!ok) {
                setNotice(error ?? "Gagal menyimpan target.");
                return;
            }
            setNotice(String(data?.message || "Target disimpan."));
            if (data?.ok) {
                setShowForm(false);
                await loadData(month);
            }
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async (id: number) => {
        if (deletingId !== null || !confirm("Hapus target ini?")) return;
        setDeletingId(id);
        setNotice(null);
        try {
            const { ok, error } = await fetchJson(`/sales-targets/${id}`, {
                method: "DELETE",
            });
            if (!ok) {
                setNotice(error ?? "Gagal menghapus target.");
                return;
            }
            await loadData(month);
        } finally {
            setDeletingId(null);
        }
    };

    const barWidth = (pct: number) => `${Math.max(0, Math.min(100, pct))}%`;

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <label className="text-xs font-semibold text-text-secondary">
                        Bulan Target
                    </label>
                    <input
                        type="month"
                        value={month}
                        onChange={(e) => setMonth(e.target.value)}
                        className="h-9 rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                    />
                </div>
                {canManage && (
                    <button
                        type="button"
                        onClick={() => setShowForm((v) => !v)}
                        className={btn.primary}
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Atur Target dan Komisi
                    </button>
                )}
            </div>

            {notice && (
                <div className="rounded-xl border border-indigo-200 bg-indigo-50/70 px-4 py-2.5 text-xs text-navy">
                    {notice}
                </div>
            )}

            {showForm && canManage && (
                <SectionCard title="Tambah atau Ubah Target Bulanan">
                    <form
                        onSubmit={handleSave}
                        className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
                    >
                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Jenis Target
                            </label>
                            <select
                                value={form.scope_type}
                                onChange={(e) => {
                                    const next = e.target.value as
                                        | "channel"
                                        | "host";
                                    setForm((f) => ({
                                        ...f,
                                        scope_type: next,
                                        scope_key:
                                            next === "channel"
                                                ? "all"
                                                : detectedHosts[0]?.host_name ||
                                                  "",
                                        scope_label:
                                            next === "channel"
                                                ? "Semua Kanal JUNSO"
                                                : detectedHosts[0]?.host_name ||
                                                  "",
                                    }));
                                }}
                                className="h-9 w-full rounded-xl border border-border-subtle bg-surface px-3 text-xs"
                            >
                                <option value="channel">Target Kanal</option>
                                <option value="host">
                                    Target dan Komisi Host LIVE
                                </option>
                            </select>
                        </div>

                        {form.scope_type === "channel" ? (
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Pilih Kanal
                                </label>
                                <select
                                    value={form.scope_key}
                                    onChange={(e) => {
                                        const labels: Record<string, string> = {
                                            all: "Semua Kanal JUNSO",
                                            tiktok: "TikTok Shop",
                                            shopee: "Shopee",
                                            web_junso: "Website junso.id",
                                            offline_event: "Event Offline",
                                        };
                                        setForm((f) => ({
                                            ...f,
                                            scope_key: e.target.value,
                                            scope_label:
                                                labels[e.target.value] ??
                                                e.target.value,
                                        }));
                                    }}
                                    className="h-9 w-full rounded-xl border border-border-subtle bg-surface px-3 text-xs"
                                >
                                    <option value="all">Semua Kanal</option>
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
                        ) : (
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Nama Host LIVE
                                </label>
                                <input
                                    type="text"
                                    required
                                    list="detected-live-hosts"
                                    value={form.scope_key}
                                    onChange={(e) =>
                                        setForm((f) => ({
                                            ...f,
                                            scope_key: e.target.value,
                                            scope_label: e.target.value,
                                        }))
                                    }
                                    placeholder="Nama Host sesuai data LIVE"
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                />
                                <datalist id="detected-live-hosts">
                                    {detectedHosts.map((h) => (
                                        <option
                                            key={h.host_name}
                                            value={h.host_name}
                                        />
                                    ))}
                                </datalist>
                            </div>
                        )}

                        <div>
                            <label className="mb-1 block text-xs font-semibold">
                                Target Pcs / Unit
                            </label>
                            <input
                                type="number"
                                min={0}
                                required
                                value={form.target_units}
                                onChange={(e) =>
                                    setForm((f) => ({
                                        ...f,
                                        target_units: e.target.value,
                                    }))
                                }
                                className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                            />
                        </div>

                        {canViewFinancials && (
                            <div>
                                <label className="mb-1 block text-xs font-semibold">
                                    Target Omzet / GMV (Rp)
                                </label>
                                <input
                                    type="number"
                                    min={0}
                                    value={form.target_gmv}
                                    onChange={(e) =>
                                        setForm((f) => ({
                                            ...f,
                                            target_gmv: e.target.value,
                                        }))
                                    }
                                    className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                />
                            </div>
                        )}

                        {form.scope_type === "host" && (
                            <>
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Komisi GMV (%)
                                    </label>
                                    <input
                                        type="number"
                                        step="0.1"
                                        min={0}
                                        max={50}
                                        value={form.commission_percent}
                                        onChange={(e) =>
                                            setForm((f) => ({
                                                ...f,
                                                commission_percent:
                                                    e.target.value,
                                            }))
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                                {canViewFinancials && (
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold">
                                            Bonus per Pcs (Rp)
                                        </label>
                                        <input
                                            type="number"
                                            min={0}
                                            value={form.bonus_per_unit}
                                            onChange={(e) =>
                                                setForm((f) => ({
                                                    ...f,
                                                    bonus_per_unit:
                                                        e.target.value,
                                                }))
                                            }
                                            className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                        />
                                    </div>
                                )}
                                <div>
                                    <label className="mb-1 block text-xs font-semibold">
                                        Syarat Minimal Capai (%)
                                    </label>
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        value={form.min_achievement_pct}
                                        onChange={(e) =>
                                            setForm((f) => ({
                                                ...f,
                                                min_achievement_pct:
                                                    e.target.value,
                                            }))
                                        }
                                        className="h-9 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] sm:text-[13px]"
                                    />
                                </div>
                            </>
                        )}

                        <div className="flex justify-end gap-2 sm:col-span-2 lg:col-span-4">
                            <button
                                type="button"
                                onClick={() => setShowForm(false)}
                                className={btn.secondary}
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={saving}
                                className={btn.primary}
                            >
                                {saving ? "Menyimpan..." : "Simpan Target"}
                            </button>
                        </div>
                    </form>
                </SectionCard>
            )}

            <SectionCard title="Pencapaian Target Penjualan per Kanal">
                {loading ? (
                    <p className="py-6 text-center text-xs text-text-muted">
                        Memuat target penjualan...
                    </p>
                ) : channelTargets.length === 0 ? (
                    <div className="py-6 text-center text-xs text-text-muted">
                        <Target className="mx-auto mb-1.5 h-6 w-6 opacity-40" />
                        Belum ada target kanal yang diatur untuk bulan {month}.
                    </div>
                ) : (
                    <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                        {channelTargets.map((row) => (
                            <div
                                key={row.id}
                                className="rounded-xl border border-border-subtle bg-surface p-4"
                            >
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <p className="text-sm font-semibold text-text-primary">
                                            {row.scope_label}
                                        </p>
                                        <p className="text-[11px] text-text-muted">
                                            {row.actual_orders} pesanan lunas
                                        </p>
                                    </div>
                                    {canManage && (
                                        <button
                                            type="button"
                                            onClick={() =>
                                                void handleDelete(row.id)
                                            }
                                            className="rounded-lg p-1 text-text-muted hover:bg-rose-50 hover:text-rose-600"
                                            title="Hapus target"
                                        >
                                            <Trash2 className="h-3.5 w-3.5" />
                                        </button>
                                    )}
                                </div>

                                <div className="mt-3 space-y-2 text-xs">
                                    <div>
                                        <div className="flex justify-between">
                                            <span className="text-text-muted">
                                                Unit Terjual
                                            </span>
                                            <span className="font-semibold tabular-nums">
                                                {row.actual_units} /{" "}
                                                {row.target_units} pcs (
                                                {row.unit_progress_pct}%)
                                            </span>
                                        </div>
                                        <div className="mt-1 h-2 overflow-hidden rounded-full bg-surface-muted">
                                            <div
                                                className="h-full rounded-full bg-navy"
                                                style={{
                                                    width: barWidth(
                                                        row.unit_progress_pct,
                                                    ),
                                                }}
                                            />
                                        </div>
                                    </div>

                                    {canViewFinancials &&
                                        row.target_gmv !== null &&
                                        row.target_gmv > 0 && (
                                            <div>
                                                <div className="flex justify-between">
                                                    <span className="text-text-muted">
                                                        Omzet / GMV
                                                    </span>
                                                    <span className="font-semibold tabular-nums">
                                                        {formatRupiah(
                                                            row.actual_gmv ?? 0,
                                                        )}{" "}
                                                        /{" "}
                                                        {formatRupiah(
                                                            row.target_gmv,
                                                        )}{" "}
                                                        (
                                                        {row.gmv_progress_pct ??
                                                            0}
                                                        %)
                                                    </span>
                                                </div>
                                                <div className="mt-1 h-2 overflow-hidden rounded-full bg-surface-muted">
                                                    <div
                                                        className="h-full rounded-full bg-emerald-600"
                                                        style={{
                                                            width: barWidth(
                                                                row.gmv_progress_pct ??
                                                                    0,
                                                            ),
                                                        }}
                                                    />
                                                </div>
                                            </div>
                                        )}
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </SectionCard>

            <SectionCard
                title="Target dan Kalkulasi Komisi Host LIVE"
                action={
                    canViewFinancials && totalHostBonus !== null ? (
                        <span className="rounded-lg bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800 tabular-nums">
                            Total Estimasi Bonus: {formatRupiah(totalHostBonus)}
                        </span>
                    ) : undefined
                }
            >
                {hostTargets.length === 0 ? (
                    <div className="py-6 text-center text-xs text-text-muted">
                        <Award className="mx-auto mb-1.5 h-6 w-6 opacity-40" />
                        Belum ada target Host LIVE pada bulan {month}.
                    </div>
                ) : (
                    <>
                        <div className="space-y-2.5 md:hidden">
                            {hostTargets.map((h) => (
                                <div
                                    key={h.id}
                                    className="rounded-xl border border-border-subtle bg-surface-muted/35 p-3 text-xs"
                                >
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <p className="font-semibold text-text-primary">
                                                {h.scope_label}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                Minimal {h.min_achievement_pct}% · Komisi{" "}
                                                {h.commission_percent}% · {h.sessions_count}{" "}
                                                sesi
                                            </p>
                                        </div>
                                        <div className="flex shrink-0 items-center gap-1.5">
                                            <span
                                                className={`inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold ${
                                                    h.eligible_bonus
                                                        ? "bg-emerald-50 text-emerald-700"
                                                        : "bg-slate-100 text-slate-600"
                                                }`}
                                            >
                                                {h.eligible_bonus
                                                    ? "Memenuhi Syarat"
                                                    : "Belum Capai"}
                                            </span>
                                            {canManage && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        void handleDelete(h.id)
                                                    }
                                                    aria-label={`Hapus target host ${h.scope_label}`}
                                                    className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-text-muted hover:bg-rose-50 hover:text-rose-600"
                                                    title="Hapus"
                                                >
                                                    <Trash2 className="h-4 w-4" />
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                    <div className="mt-2.5 grid grid-cols-2 gap-2 border-t border-border-subtle pt-2 text-[11px] tabular-nums">
                                        <div>
                                            <span className="block text-text-muted">
                                                Realisasi Pcs
                                            </span>
                                            <span className="font-semibold text-text-primary">
                                                {h.actual_units} / {h.target_units} (
                                                {h.unit_progress_pct}%)
                                            </span>
                                        </div>
                                        {canViewFinancials && (
                                            <div>
                                                <span className="block text-text-muted">
                                                    Realisasi GMV
                                                </span>
                                                <span className="font-semibold text-text-primary">
                                                    {formatRupiah(h.actual_gmv ?? 0)}
                                                </span>
                                            </div>
                                        )}
                                    </div>
                                    {canViewFinancials && (
                                        <div className="mt-2 flex items-center justify-between border-t border-border-subtle/70 pt-2 text-[11px] tabular-nums">
                                            <span className="text-text-muted">
                                                Estimasi Komisi
                                            </span>
                                            <span className="font-semibold text-emerald-700">
                                                {formatRupiah(h.estimated_bonus ?? 0)}
                                            </span>
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>

                        <div className="hidden overflow-x-auto rounded-xl border border-border-subtle md:block">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-border-subtle bg-surface-muted/50 text-[11px] text-text-muted">
                                    <tr>
                                        <th className="px-3 py-2">Host LIVE</th>
                                        <th className="px-3 py-2 text-right">
                                            Sesi
                                        </th>
                                        <th className="px-3 py-2 text-right">
                                            Realisasi Pcs
                                        </th>
                                        {canViewFinancials && (
                                            <th className="px-3 py-2 text-right">
                                                Realisasi GMV
                                            </th>
                                        )}
                                        <th className="px-3 py-2 text-center">
                                            Status Bonus
                                        </th>
                                        {canViewFinancials && (
                                            <th className="px-3 py-2 text-right">
                                                Estimasi Komisi
                                            </th>
                                        )}
                                        {canManage && <th className="px-3 py-2" />}
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle">
                                    {hostTargets.map((h) => (
                                        <tr key={h.id}>
                                            <td className="px-3 py-2.5 font-semibold text-text-primary">
                                                {h.scope_label}
                                                <p className="text-[10.5px] font-normal text-text-muted">
                                                    Minimal capai{" "}
                                                    {h.min_achievement_pct}% ·
                                                    Komisi {h.commission_percent}%
                                                </p>
                                            </td>
                                            <td className="px-3 py-2.5 text-right tabular-nums">
                                                {h.sessions_count}
                                            </td>
                                            <td className="px-3 py-2.5 text-right tabular-nums">
                                                <span className="font-semibold">
                                                    {h.actual_units}
                                                </span>{" "}
                                                / {h.target_units} (
                                                {h.unit_progress_pct}%)
                                            </td>
                                            {canViewFinancials && (
                                                <td className="px-3 py-2.5 text-right tabular-nums">
                                                    {formatRupiah(
                                                        h.actual_gmv ?? 0,
                                                    )}
                                                    <p className="text-[10.5px] text-text-muted">
                                                        Target{" "}
                                                        {formatRupiah(
                                                            h.target_gmv ?? 0,
                                                        )}
                                                    </p>
                                                </td>
                                            )}
                                            <td className="px-3 py-2.5 text-center">
                                                <span
                                                    className={`inline-flex rounded-md px-2 py-0.5 text-[11px] font-semibold ${
                                                        h.eligible_bonus
                                                            ? "bg-emerald-50 text-emerald-700"
                                                            : "bg-slate-100 text-slate-600"
                                                    }`}
                                                >
                                                    {h.eligible_bonus
                                                        ? "Memenuhi Syarat"
                                                        : "Belum Capai"}
                                                </span>
                                            </td>
                                            {canViewFinancials && (
                                                <td className="px-3 py-2.5 text-right font-semibold text-emerald-700 tabular-nums">
                                                    {formatRupiah(
                                                        h.estimated_bonus ?? 0,
                                                    )}
                                                </td>
                                            )}
                                            {canManage && (
                                                <td className="px-3 py-2.5 text-right">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            void handleDelete(h.id)
                                                        }
                                                        aria-label={`Hapus target host ${h.scope_label}`}
                                                        className="inline-flex h-8 w-8 items-center justify-center rounded-lg text-text-muted hover:bg-rose-50 hover:text-rose-600"
                                                        title="Hapus"
                                                    >
                                                        <Trash2 className="h-3.5 w-3.5" />
                                                    </button>
                                                </td>
                                            )}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}
            </SectionCard>
        </div>
    );
}
