import { router, useForm } from "@inertiajs/react";
import {
    Check,
    Copy,
    ExternalLink,
    Link2,
    MessageCircle,
    MousePointerClick,
    Plus,
    Power,
    RefreshCw,
    Sparkles,
    Trash2,
    X,
} from "lucide-react";
import { useState } from "react";
import { SectionCard } from "@/components/ui";
import { formatDateTime } from "@/lib/format";

export type AffiliateTrackingLinkRow = {
    id: number;
    code: string;
    tracking_url: string;
    title: string;
    channel: string;
    channel_label: string;
    destination_url: string;
    tiktok_share_link: string | null;
    tiktok_material_id: string | null;
    tiktok_link_status: string | null;
    tiktok_link_note: string | null;
    creator_username: string | null;
    affiliate_submission_id: number | null;
    affiliate_name: string | null;
    wa_share_url: string | null;
    sku: string | null;
    sku_name: string | null;
    utm_campaign: string | null;
    clicks_total: number;
    unique_clicks: number;
    last_clicked_at: string | null;
    is_active: boolean;
    created_by_name: string | null;
    created_at: string | null;
};

export type AffiliateTrackingLinksData = {
    summary: {
        total_links: number;
        active_links: number;
        total_clicks: number;
        unique_clicks: number;
        tiktok_synced_links: number;
    };
    links: AffiliateTrackingLinkRow[];
    channels: Array<{ value: string; label: string }>;
    memberOptions: Array<{
        id: number;
        full_name: string;
        tiktok_username: string | null;
        status: string;
    }>;
    skuOptions: Array<{
        id: number;
        sku: string;
        name: string;
        tiktok_product_id: string | null;
        tiktok_url: string | null;
        web_url: string;
    }>;
};

const CHANNEL_BADGE: Record<string, string> = {
    tiktok: "border-slate-300 bg-slate-900 text-white",
    web_junso: "border-indigo-200 bg-indigo-50 text-navy",
    shopee: "border-orange-200 bg-orange-50 text-orange-700",
    instagram: "border-pink-200 bg-pink-50 text-pink-700",
    whatsapp: "border-emerald-200 bg-emerald-50 text-emerald-700",
};

export function AffiliateTrackingLinksSection({
    data,
    canManage,
    tiktokConnected,
    onChanged,
}: {
    data: AffiliateTrackingLinksData;
    canManage: boolean;
    tiktokConnected: boolean;
    onChanged: () => void;
}) {
    const [showCreate, setShowCreate] = useState(false);
    const [copiedCode, setCopiedCode] = useState<string | null>(null);
    const [busyId, setBusyId] = useState<number | null>(null);

    const form = useForm({
        affiliate_submission_id: "",
        master_sku_id: "",
        creator_username: "",
        title: "",
        channel: "tiktok",
        destination_url: "",
        code: "",
        utm_campaign: "",
        tiktok_material_id: "",
        tiktok_collaboration_id: "",
        generate_tiktok_link: false,
    });

    const copyUrl = async (url: string, key: string) => {
        try {
            await navigator.clipboard.writeText(url);
            setCopiedCode(key);
            window.setTimeout(() => setCopiedCode(null), 2000);
        } catch {
            window.prompt("Salin Tracking Link:", url);
        }
    };

    const handlePickMember = (memberId: string) => {
        form.setData("affiliate_submission_id", memberId);
        const found = data.memberOptions.find((m) => String(m.id) === memberId);
        if (found) {
            if (found.tiktok_username) {
                form.setData("creator_username", found.tiktok_username);
            }
            if (!form.data.title.trim()) {
                form.setData(
                    "title",
                    `Promo JUNSO — ${found.tiktok_username || found.full_name}`,
                );
            }
        }
    };

    const handlePickSku = (skuId: string) => {
        form.setData("master_sku_id", skuId);
        const found = data.skuOptions.find((s) => String(s.id) === skuId);
        if (found) {
            const preferredUrl =
                form.data.channel === "tiktok" && found.tiktok_url
                    ? found.tiktok_url
                    : found.web_url;
            form.setData("destination_url", preferredUrl);
            if (found.tiktok_product_id) {
                form.setData("tiktok_material_id", found.tiktok_product_id);
            }
            if (!form.data.title.trim()) {
                form.setData("title", `Affiliate ${found.name}`);
            }
        }
    };

    const handleChannelChange = (nextChannel: string) => {
        form.setData("channel", nextChannel);
        if (form.data.master_sku_id) {
            const found = data.skuOptions.find(
                (s) => String(s.id) === form.data.master_sku_id,
            );
            if (found) {
                form.setData(
                    "destination_url",
                    nextChannel === "tiktok" && found.tiktok_url
                        ? found.tiktok_url
                        : found.web_url,
                );
            }
        }
    };

    const submitCreate = (e: React.FormEvent) => {
        e.preventDefault();
        if (!form.data.title.trim()) return;
        form.transform((d) => ({
            ...d,
            affiliate_submission_id:
                d.affiliate_submission_id === ""
                    ? null
                    : Number(d.affiliate_submission_id),
            master_sku_id:
                d.master_sku_id === "" ? null : Number(d.master_sku_id),
        }));
        form.post("/affiliates/tracking-links", {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setShowCreate(false);
                onChanged();
            },
        });
    };

    const handleToggle = (link: AffiliateTrackingLinkRow) => {
        setBusyId(link.id);
        router.patch(
            `/affiliates/tracking-links/${link.id}/toggle`,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusyId(null);
                    onChanged();
                },
            },
        );
    };

    const handleRegenerateTikTok = (link: AffiliateTrackingLinkRow) => {
        setBusyId(link.id);
        router.post(
            `/affiliates/tracking-links/${link.id}/tiktok-link`,
            {},
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusyId(null);
                    onChanged();
                },
            },
        );
    };

    const handleDelete = (link: AffiliateTrackingLinkRow) => {
        if (!window.confirm(`Hapus tracking link "${link.title}"?`)) {
            return;
        }
        setBusyId(link.id);
        router.delete(`/affiliates/tracking-links/${link.id}`, {
            preserveScroll: true,
            onFinish: () => {
                setBusyId(null);
                onChanged();
            },
        });
    };

    return (
        <div id="tracking-links-section">
            <SectionCard
                title="Kelola Tracking Link Affiliate"
                subtitle="Buat link pelacak khusus untuk tiap anggota affiliate dan produk. Setiap klik, total maupun unik, langsung tercatat dan bisa dipakai bersama TikTok Affiliate Tracking Link."
                action={
                    canManage ? (
                        <button
                            type="button"
                            onClick={() => setShowCreate((prev) => !prev)}
                            className="inline-flex h-8 items-center gap-1.5 rounded-lg bg-navy px-3 text-xs font-semibold text-white hover:bg-navy-hover"
                        >
                            {showCreate ? (
                                <>
                                    <X className="h-3.5 w-3.5" />
                                    Tutup Form
                                </>
                            ) : (
                                <>
                                    <Plus className="h-3.5 w-3.5" />
                                    Buat Tracking Link
                                </>
                            )}
                        </button>
                    ) : (
                        <span className="inline-flex items-center gap-1 text-[11px] font-medium text-text-muted">
                            <MousePointerClick className="h-3.5 w-3.5 text-teal-600" />
                            {data.summary.total_clicks.toLocaleString("id-ID")}{" "}
                            klik live
                        </span>
                    )
                }
            >
                <div className="space-y-4">
                    {/* 4 Mini KPI */}
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2">
                            <p className="text-[11px] text-text-muted">
                                Tracking Link Aktif
                            </p>
                            <p className="mt-0.5 text-base font-bold text-navy tabular-nums">
                                {data.summary.active_links} /{" "}
                                {data.summary.total_links}
                            </p>
                        </div>
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2">
                            <p className="text-[11px] text-text-muted">
                                Total Klik
                            </p>
                            <p className="mt-0.5 text-base font-bold text-teal-700 tabular-nums">
                                {data.summary.total_clicks.toLocaleString(
                                    "id-ID",
                                )}
                            </p>
                        </div>
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2">
                            <p className="text-[11px] text-text-muted">
                                Klik Pengunjung Unik
                            </p>
                            <p className="mt-0.5 text-base font-bold text-emerald-700 tabular-nums">
                                {data.summary.unique_clicks.toLocaleString(
                                    "id-ID",
                                )}
                            </p>
                        </div>
                        <div className="rounded-xl border border-border-subtle bg-surface-muted/40 px-3 py-2">
                            <p className="text-[11px] text-text-muted">
                                Link TikTok Resmi
                            </p>
                            <p className="mt-0.5 text-base font-bold text-text-primary tabular-nums">
                                {data.summary.tiktok_synced_links} link
                            </p>
                        </div>
                    </div>

                    {/* Form Buat Tracking Link */}
                    {canManage && showCreate && (
                        <form
                            onSubmit={submitCreate}
                            className="space-y-3 rounded-[10px] border border-indigo-200/80 bg-indigo-50/35 p-4"
                        >
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                        Anggota Affiliate (Opsional)
                                    </label>
                                    <select
                                        value={
                                            form.data.affiliate_submission_id
                                        }
                                        onChange={(e) =>
                                            handlePickMember(e.target.value)
                                        }
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    >
                                        <option value="">
                                            — Umum / Kampanye —
                                        </option>
                                        {data.memberOptions.map((m) => (
                                            <option key={m.id} value={m.id}>
                                                {m.full_name}
                                                {m.tiktok_username
                                                    ? ` (${m.tiktok_username})`
                                                    : ""}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                        Produk JUNSO (Opsional)
                                    </label>
                                    <select
                                        value={form.data.master_sku_id}
                                        onChange={(e) =>
                                            handlePickSku(e.target.value)
                                        }
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    >
                                        <option value="">
                                            — Bebas / URL Manual —
                                        </option>
                                        {data.skuOptions.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.sku} · {s.name}
                                                {s.tiktok_product_id
                                                    ? " [TikTok]"
                                                    : ""}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                        Kanal Tujuan *
                                    </label>
                                    <select
                                        value={form.data.channel}
                                        onChange={(e) =>
                                            handleChannelChange(e.target.value)
                                        }
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    >
                                        {data.channels.map((ch) => (
                                            <option
                                                key={ch.value}
                                                value={ch.value}
                                            >
                                                {ch.label}
                                            </option>
                                        ))}
                                    </select>
                                </div>

                                <div className="sm:col-span-2 lg:col-span-2">
                                    <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                        Judul Tracking Link *
                                    </label>
                                    <input
                                        type="text"
                                        required
                                        value={form.data.title}
                                        onChange={(e) =>
                                            form.setData(
                                                "title",
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Contoh: Promo Flash Sale Sepatu Junso — @rina_style"
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                    {form.errors.title && (
                                        <p className="mt-1 text-[11px] text-rose-600">
                                            {form.errors.title}
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                        Kode Pendek (Opsional)
                                    </label>
                                    <div className="flex items-center overflow-hidden rounded-xl border border-border-subtle bg-surface focus-within:border-navy">
                                        <span className="bg-surface-muted px-2.5 py-2 font-mono text-[11px] text-text-muted">
                                            /t/
                                        </span>
                                        <input
                                            type="text"
                                            value={form.data.code}
                                            onChange={(e) =>
                                                form.setData(
                                                    "code",
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="otomatis"
                                            className="w-full px-2.5 py-2 font-mono text-[14px] sm:text-[13px] outline-none"
                                        />
                                    </div>
                                    {form.errors.code && (
                                        <p className="mt-1 text-[11px] text-rose-600">
                                            {form.errors.code}
                                        </p>
                                    )}
                                </div>

                                <div className="sm:col-span-2">
                                    <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                        URL Tujuan (Kosongkan jika pakai link
                                        produk terpilih)
                                    </label>
                                    <input
                                        type="url"
                                        value={form.data.destination_url}
                                        onChange={(e) =>
                                            form.setData(
                                                "destination_url",
                                                e.target.value,
                                            )
                                        }
                                        placeholder="https://shop.tiktok.com/... atau https://junso.id/..."
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                    {form.errors.destination_url && (
                                        <p className="mt-1 text-[11px] text-rose-600">
                                            {form.errors.destination_url}
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <label className="mb-1 block text-[11px] font-semibold text-text-primary">
                                        ID Produk TikTok (Opsional)
                                    </label>
                                    <input
                                        type="text"
                                        value={form.data.tiktok_material_id}
                                        onChange={(e) =>
                                            form.setData(
                                                "tiktok_material_id",
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Otomatis dari produk TikTok"
                                        className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                    />
                                </div>
                            </div>

                            {tiktokConnected && (
                                <label className="flex cursor-pointer items-start gap-2 rounded-xl border border-teal-200 bg-white/80 px-3 py-2 text-xs text-teal-950">
                                    <input
                                        type="checkbox"
                                        checked={form.data.generate_tiktok_link}
                                        onChange={(e) =>
                                            form.setData(
                                                "generate_tiktok_link",
                                                e.target.checked,
                                            )
                                        }
                                        className="mt-0.5 h-3.5 w-3.5 accent-teal-700"
                                    />
                                    <span>
                                        <strong>
                                            Sekalian buat link undangan resmi
                                            TikTok Target Collaboration
                                        </strong>{" "}
                                        <span className="text-[11px] text-text-muted">
                                            TikTok hanya menyediakan link resmi
                                            untuk Target Collaboration yang
                                            sudah dibuat di Seller Center, bukan
                                            dari ID produk. Link pelacak JUNSO{" "}
                                            <code>/t/kode</code> tetap langsung
                                            aktif.
                                        </span>
                                        {form.data.generate_tiktok_link && (
                                            <input
                                                type="text"
                                                inputMode="numeric"
                                                value={
                                                    form.data
                                                        .tiktok_collaboration_id
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        "tiktok_collaboration_id",
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="ID Target Collaboration"
                                                className="mt-2 w-full rounded-lg border border-teal-200 bg-surface px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                                            />
                                        )}
                                        {form.errors
                                            .tiktok_collaboration_id && (
                                            <p className="mt-1 text-[11px] text-rose-600">
                                                {
                                                    form.errors
                                                        .tiktok_collaboration_id
                                                }
                                            </p>
                                        )}
                                    </span>
                                </label>
                            )}

                            <div className="flex justify-end gap-2">
                                <button
                                    type="button"
                                    onClick={() => setShowCreate(false)}
                                    className="rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-xs font-semibold text-text-muted hover:text-text-primary"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={
                                        form.processing ||
                                        !form.data.title.trim()
                                    }
                                    className="inline-flex items-center gap-1.5 rounded-lg bg-navy px-4 py-1.5 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                >
                                    <Link2 className="h-3.5 w-3.5" />
                                    {form.processing
                                        ? "Membuat..."
                                        : "Simpan dan Aktifkan Link"}
                                </button>
                            </div>
                        </form>
                    )}

                    {/* Daftar Tracking Links */}
                    {data.links.length === 0 ? (
                        <div className="rounded-xl border border-dashed border-border-subtle py-7 text-center text-xs text-text-muted">
                            <Link2 className="mx-auto mb-2 h-6 w-6 opacity-40" />
                            <p className="font-semibold text-text-primary">
                                Belum ada Affiliate Tracking Link
                            </p>
                            <p className="mt-0.5 text-[11px]">
                                {canManage
                                    ? 'Klik "Buat Tracking Link" di kanan atas untuk membuat link pelacak khusus per affiliate dan produk.'
                                    : "Tracking link yang dibuat Owner atau Administrator akan muncul otomatis di sini untuk dibagikan ke affiliate."}
                            </p>
                        </div>
                    ) : (
                        <>
                            {/* HP: kartu */}
                            <ul className="space-y-2.5 md:hidden">
                                {data.links.map((link) => (
                                    <li
                                        key={link.id}
                                        className={`rounded-xl border border-border-subtle p-3 ${
                                            link.is_active ? "" : "opacity-60"
                                        }`}
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <span
                                                        className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                                            CHANNEL_BADGE[
                                                                link.channel
                                                            ] ??
                                                            "border-border-subtle bg-surface-muted text-text-secondary"
                                                        }`}
                                                    >
                                                        {link.channel_label}
                                                    </span>
                                                    {!link.is_active && (
                                                        <span className="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-semibold text-slate-700">
                                                            Nonaktif
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="mt-1 text-xs font-semibold text-text-primary">
                                                    {link.title}
                                                </p>
                                                <p className="text-[11px] text-text-muted">
                                                    {link.affiliate_name ||
                                                        link.creator_username ||
                                                        "Kampanye Umum"}
                                                    {link.sku
                                                        ? ` · ${link.sku}`
                                                        : ""}
                                                </p>
                                            </div>
                                            <div className="shrink-0 text-right tabular-nums">
                                                <p className="text-sm font-bold text-teal-700">
                                                    {link.clicks_total.toLocaleString(
                                                        "id-ID",
                                                    )}{" "}
                                                    klik
                                                </p>
                                                <p className="text-[10px] text-text-muted">
                                                    {link.unique_clicks.toLocaleString(
                                                        "id-ID",
                                                    )}{" "}
                                                    unik
                                                </p>
                                            </div>
                                        </div>

                                        <div className="mt-2 flex items-center justify-between gap-2 rounded-lg bg-surface-muted/70 px-2.5 py-1.5">
                                            <span className="truncate font-mono text-[11px] font-medium text-navy">
                                                {link.tracking_url}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    void copyUrl(
                                                        link.tracking_url,
                                                        link.code,
                                                    )
                                                }
                                                className="inline-flex shrink-0 items-center gap-1 rounded-md bg-navy px-2 py-1 text-[10px] font-semibold text-white"
                                            >
                                                {copiedCode === link.code ? (
                                                    <>
                                                        <Check className="h-3 w-3" />
                                                        Tersalin
                                                    </>
                                                ) : (
                                                    <>
                                                        <Copy className="h-3 w-3" />
                                                        Salin
                                                    </>
                                                )}
                                            </button>
                                        </div>

                                        {link.tiktok_share_link && (
                                            <p className="mt-1.5 flex items-center gap-1 text-[10px] font-medium text-emerald-700">
                                                <Sparkles className="h-3 w-3 shrink-0" />
                                                Terhubung TikTok API Link
                                            </p>
                                        )}
                                        {link.tiktok_link_note &&
                                            !link.tiktok_share_link && (
                                                <p className="mt-1.5 text-[10px] text-amber-800">
                                                    {link.tiktok_link_note}
                                                </p>
                                            )}

                                        <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                            <a
                                                href={
                                                    link.tiktok_share_link ||
                                                    link.tracking_url
                                                }
                                                target="_blank"
                                                rel="noreferrer noopener"
                                                className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-semibold text-navy"
                                            >
                                                <ExternalLink className="h-3 w-3" />
                                                Buka
                                            </a>
                                            {link.wa_share_url && (
                                                <a
                                                    href={link.wa_share_url}
                                                    target="_blank"
                                                    rel="noreferrer noopener"
                                                    className="inline-flex items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700"
                                                >
                                                    <MessageCircle className="h-3 w-3" />
                                                    Kirim WA
                                                </a>
                                            )}
                                            {canManage &&
                                                tiktokConnected &&
                                                !link.tiktok_share_link && (
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            busyId === link.id
                                                        }
                                                        onClick={() =>
                                                            handleRegenerateTikTok(
                                                                link,
                                                            )
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2 py-1 text-[11px] font-semibold text-navy disabled:opacity-50"
                                                    >
                                                        <RefreshCw
                                                            className={`h-3 w-3 ${busyId === link.id ? "animate-spin" : ""}`}
                                                        />
                                                        TikTok API
                                                    </button>
                                                )}
                                            {canManage && (
                                                <>
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            busyId === link.id
                                                        }
                                                        onClick={() =>
                                                            handleToggle(link)
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg border border-border-subtle px-2 py-1 text-[11px] font-semibold text-text-secondary"
                                                    >
                                                        <Power className="h-3 w-3" />
                                                        {link.is_active
                                                            ? "Nonaktifkan"
                                                            : "Aktifkan"}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            busyId === link.id
                                                        }
                                                        onClick={() =>
                                                            handleDelete(link)
                                                        }
                                                        className="inline-flex items-center gap-1 rounded-lg border border-rose-200 px-2 py-1 text-[11px] font-semibold text-rose-600"
                                                    >
                                                        <Trash2 className="h-3 w-3" />
                                                        Hapus
                                                    </button>
                                                </>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>

                            {/* Tablet dan Desktop: tabel */}
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-xs">
                                    <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                        <tr>
                                            <th className="py-2 pr-3">
                                                Tracking Link dan Produk
                                            </th>
                                            <th className="px-3 py-2">
                                                Anggota Affiliate
                                            </th>
                                            <th className="px-3 py-2">
                                                Link Pelacak (`/t/...`)
                                            </th>
                                            <th className="px-3 py-2 text-right">
                                                Klik (Unik)
                                            </th>
                                            <th className="px-3 py-2">
                                                Klik Terakhir
                                            </th>
                                            <th className="py-2 pl-3 text-right">
                                                Aksi
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border-subtle">
                                        {data.links.map((link) => (
                                            <tr
                                                key={link.id}
                                                className={
                                                    link.is_active
                                                        ? "hover:bg-surface-muted/40"
                                                        : "opacity-60"
                                                }
                                            >
                                                <td className="max-w-60 py-2.5 pr-3">
                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                        <span
                                                            className={`rounded-full border px-2 py-0.5 text-[10px] font-semibold ${
                                                                CHANNEL_BADGE[
                                                                    link.channel
                                                                ] ??
                                                                "border-border-subtle bg-surface-muted text-text-secondary"
                                                            }`}
                                                        >
                                                            {link.channel_label}
                                                        </span>
                                                        {!link.is_active && (
                                                            <span className="rounded-full bg-slate-200 px-1.5 py-0.5 text-[10px] font-semibold text-slate-700">
                                                                Nonaktif
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="mt-1 truncate font-semibold text-text-primary">
                                                        {link.title}
                                                    </p>
                                                    {link.sku && (
                                                        <p className="truncate font-mono text-[10px] text-text-muted">
                                                            {link.sku} ·{" "}
                                                            {link.sku_name}
                                                        </p>
                                                    )}
                                                </td>

                                                <td className="px-3 py-2.5">
                                                    <p className="font-semibold text-text-primary">
                                                        {link.affiliate_name ??
                                                            "Umum / Kampanye"}
                                                    </p>
                                                    {link.creator_username && (
                                                        <p className="text-[11px] font-medium text-navy">
                                                            {
                                                                link.creator_username
                                                            }
                                                        </p>
                                                    )}
                                                </td>

                                                <td className="max-w-72 px-3 py-2.5">
                                                    <div className="flex items-center gap-1.5">
                                                        <code className="truncate rounded bg-surface-muted px-2 py-0.5 font-mono text-[11px] text-navy">
                                                            {link.tracking_url}
                                                        </code>
                                                        <button
                                                            type="button"
                                                            onClick={() =>
                                                                void copyUrl(
                                                                    link.tracking_url,
                                                                    link.code,
                                                                )
                                                            }
                                                            title="Salin Tracking Link"
                                                            className="shrink-0 rounded-md border border-border-subtle p-1 text-text-muted hover:border-navy hover:text-navy"
                                                        >
                                                            {copiedCode ===
                                                            link.code ? (
                                                                <Check className="h-3.5 w-3.5 text-emerald-600" />
                                                            ) : (
                                                                <Copy className="h-3.5 w-3.5" />
                                                            )}
                                                        </button>
                                                        <a
                                                            href={
                                                                link.tracking_url
                                                            }
                                                            target="_blank"
                                                            rel="noreferrer noopener"
                                                            title="Buka link"
                                                            className="shrink-0 rounded-md border border-border-subtle p-1 text-text-muted hover:border-navy hover:text-navy"
                                                        >
                                                            <ExternalLink className="h-3.5 w-3.5" />
                                                        </a>
                                                    </div>
                                                    {link.tiktok_share_link ? (
                                                        <p className="mt-1 flex items-center gap-1 truncate text-[10px] font-medium text-emerald-700">
                                                            <Sparkles className="h-3 w-3 shrink-0" />
                                                            TikTok API Link:{" "}
                                                            {
                                                                link.tiktok_share_link
                                                            }
                                                        </p>
                                                    ) : (
                                                        link.tiktok_link_note && (
                                                            <p
                                                                title={
                                                                    link.tiktok_link_note
                                                                }
                                                                className="mt-1 truncate text-[10px] text-amber-800"
                                                            >
                                                                {
                                                                    link.tiktok_link_note
                                                                }
                                                            </p>
                                                        )
                                                    )}
                                                </td>

                                                <td className="px-3 py-2.5 text-right tabular-nums">
                                                    <p className="font-bold text-teal-700">
                                                        {link.clicks_total.toLocaleString(
                                                            "id-ID",
                                                        )}
                                                    </p>
                                                    <p className="text-[10px] text-text-muted">
                                                        {link.unique_clicks.toLocaleString(
                                                            "id-ID",
                                                        )}{" "}
                                                        unik
                                                    </p>
                                                </td>

                                                <td className="px-3 py-2.5 whitespace-nowrap text-[11px] text-text-muted tabular-nums">
                                                    {link.last_clicked_at
                                                        ? formatDateTime(
                                                              link.last_clicked_at,
                                                          )
                                                        : "Belum ada klik"}
                                                </td>

                                                <td className="py-2.5 pl-3 text-right whitespace-nowrap">
                                                    <div className="inline-flex items-center gap-1">
                                                        {link.wa_share_url && (
                                                            <a
                                                                href={
                                                                    link.wa_share_url
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer noopener"
                                                                title="Kirim Tracking Link via WhatsApp ke Affiliate"
                                                                className="inline-flex items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-2 py-1 text-[11px] font-semibold text-emerald-700 hover:bg-emerald-100"
                                                            >
                                                                <MessageCircle className="h-3 w-3" />
                                                                WA
                                                            </a>
                                                        )}
                                                        {canManage &&
                                                            tiktokConnected &&
                                                            !link.tiktok_share_link && (
                                                                <button
                                                                    type="button"
                                                                    disabled={
                                                                        busyId ===
                                                                        link.id
                                                                    }
                                                                    onClick={() =>
                                                                        handleRegenerateTikTok(
                                                                            link,
                                                                        )
                                                                    }
                                                                    title="Coba buat link resmi lewat TikTok Tracking Link API"
                                                                    className="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2 py-1 text-[11px] font-semibold text-navy hover:bg-indigo-100 disabled:opacity-50"
                                                                >
                                                                    <RefreshCw
                                                                        className={`h-3 w-3 ${busyId === link.id ? "animate-spin" : ""}`}
                                                                    />
                                                                    TikTok API
                                                                </button>
                                                            )}
                                                        {canManage && (
                                                            <>
                                                                <button
                                                                    type="button"
                                                                    disabled={
                                                                        busyId ===
                                                                        link.id
                                                                    }
                                                                    onClick={() =>
                                                                        handleToggle(
                                                                            link,
                                                                        )
                                                                    }
                                                                    title={
                                                                        link.is_active
                                                                            ? "Nonaktifkan link"
                                                                            : "Aktifkan kembali"
                                                                    }
                                                                    className="rounded-lg border border-border-subtle p-1.5 text-text-muted hover:border-navy hover:text-navy"
                                                                >
                                                                    <Power className="h-3.5 w-3.5" />
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    disabled={
                                                                        busyId ===
                                                                        link.id
                                                                    }
                                                                    onClick={() =>
                                                                        handleDelete(
                                                                            link,
                                                                        )
                                                                    }
                                                                    title="Hapus tracking link"
                                                                    className="rounded-lg border border-rose-200 p-1.5 text-rose-600 hover:bg-rose-50"
                                                                >
                                                                    <Trash2 className="h-3.5 w-3.5" />
                                                                </button>
                                                            </>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </>
                    )}
                </div>
            </SectionCard>
        </div>
    );
}
