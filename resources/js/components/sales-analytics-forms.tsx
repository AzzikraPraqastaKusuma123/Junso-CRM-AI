import { router, useForm } from "@inertiajs/react";
import {
    ClipboardCheck,
    Download,
    FileSpreadsheet,
    Plus,
    Radio,
    Trash2,
    Video,
    X,
} from "lucide-react";
import { useState } from "react";

export type SkuOption = { id: number; sku: string; name: string };
export type PillarOption = { value: string; label: string };
export type LinkedProduct = {
    id: number;
    sku: string;
    name: string;
    units: number;
};

export type LiveSessionRow = {
    id: number;
    platform: string;
    host_name: string;
    title: string | null;
    started_at: string;
    ended_at: string;
    duration_minutes: number;
    views_total: number;
    unique_viewers: number;
    viewers_total: number;
    peak_viewers: number;
    avg_watch_seconds: number;
    new_followers: number;
    likes_count: number;
    comments_count: number;
    shares_count: number;
    product_clicks: number;
    orders_count: number;
    buyers_count: number;
    units_sold: number;
    units_per_hour: number;
    ctr: number;
    conversion: number;
    products: LinkedProduct[];
    notes: string | null;
    source: string;
    creator_name: string | null;
    can_edit: boolean;
    gmv: number | null;
    gpm: number | null;
    ad_spend: number | null;
    roas: number | null;
    est_profit: number | null;
};

export type ContentPostRow = {
    id: number;
    platform: string;
    title: string;
    url: string | null;
    cover_url?: string | null;
    from_tiktok_content?: boolean;
    pillar: string;
    pillar_label: string;
    posted_at: string;
    views: number;
    likes: number;
    comments: number;
    shares: number;
    product_clicks: number;
    orders_count: number;
    units_sold: number;
    engagement_rate: number;
    ctr: number;
    conversion: number;
    orders_per_1k_views: number;
    classification:
        "bintang" | "ramai_sepi" | "konversi_tinggi" | "biasa" | null;
    products: LinkedProduct[];
    notes: string | null;
    source: string;
    creator_name: string | null;
    can_edit: boolean;
    gmv: number | null;
    ad_spend: number | null;
    roas: number | null;
};

const inputCls =
    "w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-xs outline-none focus:border-navy";
const labelCls = "mb-1 block text-xs font-semibold text-text-primary";

/** ISO (UTC) → "YYYY-MM-DDTHH:mm" dalam WIB untuk input datetime-local. */
export function toWibInput(iso: string | null | undefined): string {
    const d = iso ? new Date(iso) : new Date();
    const parts = new Intl.DateTimeFormat("en-CA", {
        timeZone: "Asia/Jakarta",
        year: "numeric",
        month: "2-digit",
        day: "2-digit",
        hour: "2-digit",
        minute: "2-digit",
        hour12: false,
    }).formatToParts(d);
    const get = (t: string) => parts.find((p) => p.type === t)?.value ?? "00";
    const hour = get("hour") === "24" ? "00" : get("hour");
    return `${get("year")}-${get("month")}-${get("day")}T${hour}:${get("minute")}`;
}

function Modal({
    title,
    icon,
    onClose,
    children,
    onSubmit,
    wide = false,
}: {
    title: string;
    icon: React.ReactNode;
    onClose: () => void;
    children: React.ReactNode;
    onSubmit: (e: React.FormEvent) => void;
    wide?: boolean;
}) {
    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4">
            <form
                onSubmit={onSubmit}
                className={`max-h-[90dvh] w-full ${wide ? "max-w-2xl" : "max-w-md"} space-y-4 overflow-y-auto rounded-2xl border border-border-subtle bg-surface p-5 shadow-xl sm:p-6`}
            >
                <div className="flex items-center justify-between gap-2 border-b border-border-subtle pb-3">
                    <div className="flex items-center gap-2">
                        {icon}
                        <h2 className="text-base font-semibold text-text-primary">
                            {title}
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
                {children}
            </form>
        </div>
    );
}

function NumberField({
    label,
    value,
    onChange,
    hint,
    error,
}: {
    label: string;
    value: number | "";
    onChange: (v: number | "") => void;
    hint?: string;
    error?: string;
}) {
    return (
        <div>
            <label className={labelCls}>{label}</label>
            <input
                type="number"
                min={0}
                inputMode="numeric"
                value={value}
                onChange={(e) =>
                    onChange(
                        e.target.value === "" ? "" : Number(e.target.value),
                    )
                }
                className={inputCls}
            />
            {hint && (
                <p className="mt-0.5 text-[11px] text-text-muted">{hint}</p>
            )}
            {error && <p className="mt-0.5 text-[11px] text-danger">{error}</p>}
        </div>
    );
}

function ProductPicker({
    options,
    value,
    onChange,
}: {
    options: SkuOption[];
    value: Array<{ id: number; units: number | "" }>;
    onChange: (v: Array<{ id: number; units: number | "" }>) => void;
}) {
    const [pick, setPick] = useState<string>("");
    const used = new Set(value.map((v) => v.id));

    return (
        <div>
            <label className={labelCls}>
                Produk yang dipromosikan dan pcs terjual
            </label>
            <div className="space-y-1.5">
                {value.map((row, idx) => {
                    const opt = options.find((o) => o.id === row.id);
                    return (
                        <div
                            key={row.id}
                            className="flex items-center gap-2 rounded-xl border border-border-subtle bg-surface-muted/40 px-2.5 py-1.5"
                        >
                            <div className="min-w-0 flex-1">
                                <p className="truncate text-xs font-semibold text-text-primary">
                                    {opt?.name ?? `SKU #${row.id}`}
                                </p>
                                <p className="text-[11px] text-text-muted">
                                    {opt?.sku}
                                </p>
                            </div>
                            <input
                                type="number"
                                min={0}
                                placeholder="pcs"
                                value={row.units}
                                onChange={(e) => {
                                    const next = [...value];
                                    next[idx] = {
                                        ...row,
                                        units:
                                            e.target.value === ""
                                                ? ""
                                                : Number(e.target.value),
                                    };
                                    onChange(next);
                                }}
                                className="w-20 rounded-lg border border-border-subtle bg-surface px-2 py-1 text-xs outline-none focus:border-navy"
                            />
                            <button
                                type="button"
                                onClick={() =>
                                    onChange(value.filter((_, i) => i !== idx))
                                }
                                className="rounded-lg p-1 text-text-muted hover:text-danger"
                                aria-label="Hapus produk"
                            >
                                <Trash2 className="h-3.5 w-3.5" />
                            </button>
                        </div>
                    );
                })}
            </div>
            <div className="mt-1.5 flex gap-2">
                <select
                    value={pick}
                    onChange={(e) => setPick(e.target.value)}
                    className={inputCls}
                >
                    <option value="">Pilih produk…</option>
                    {options
                        .filter((o) => !used.has(o.id))
                        .map((o) => (
                            <option key={o.id} value={o.id}>
                                {o.sku} — {o.name}
                            </option>
                        ))}
                </select>
                <button
                    type="button"
                    disabled={pick === ""}
                    onClick={() => {
                        onChange([...value, { id: Number(pick), units: "" }]);
                        setPick("");
                    }}
                    className="inline-flex shrink-0 items-center gap-1 rounded-xl border border-border-subtle px-3 text-xs font-semibold text-text-primary hover:border-navy disabled:opacity-50"
                >
                    <Plus className="h-3.5 w-3.5" />
                    Tambah
                </button>
            </div>
            <p className="mt-1 text-[11px] text-text-muted">
                Jika "Unit terjual" dikosongkan, totalnya diambil dari jumlah
                pcs per produk di sini.
            </p>
        </div>
    );
}

function FormActions({
    processing,
    onClose,
    label,
}: {
    processing: boolean;
    onClose: () => void;
    label: string;
}) {
    return (
        <div className="flex justify-end gap-2 border-t border-border-subtle pt-3">
            <button
                type="button"
                onClick={onClose}
                className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-primary hover:bg-surface-muted"
            >
                Batal
            </button>
            <button
                type="submit"
                disabled={processing}
                className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
            >
                {processing ? "Menyimpan…" : label}
            </button>
        </div>
    );
}

function cleanNumbers<T extends Record<string, unknown>>(data: T): T {
    const out: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(data)) {
        out[k] = v === "" ? null : v;
    }
    return out as T;
}

export function LiveSessionModal({
    session,
    skuOptions,
    canViewFinancials,
    onClose,
}: {
    session: LiveSessionRow | null;
    skuOptions: SkuOption[];
    canViewFinancials: boolean;
    onClose: () => void;
}) {
    const now = new Date();
    const form = useForm({
        host_name: session?.host_name ?? "",
        title: session?.title ?? "",
        platform: session?.platform ?? "tiktok",
        started_at: toWibInput(
            session?.started_at ??
                new Date(now.getTime() - 2 * 3600_000).toISOString(),
        ),
        ended_at: toWibInput(session?.ended_at ?? now.toISOString()),
        views_total: (session?.views_total ?? "") as number | "",
        unique_viewers: (session?.unique_viewers ?? "") as number | "",
        viewers_total: (session?.viewers_total ?? "") as number | "",
        peak_viewers: (session?.peak_viewers ?? "") as number | "",
        avg_watch_seconds: (session?.avg_watch_seconds ?? "") as number | "",
        new_followers: (session?.new_followers ?? "") as number | "",
        likes_count: (session?.likes_count ?? "") as number | "",
        comments_count: (session?.comments_count ?? "") as number | "",
        shares_count: (session?.shares_count ?? "") as number | "",
        product_clicks: (session?.product_clicks ?? "") as number | "",
        orders_count: (session?.orders_count ?? "") as number | "",
        buyers_count: (session?.buyers_count ?? "") as number | "",
        units_sold: (session?.units_sold ?? "") as number | "",
        gmv: (session?.gmv ?? "") as number | "",
        ad_spend: (session?.ad_spend ?? "") as number | "",
        notes: session?.notes ?? "",
        products: (session?.products ?? []).map((p) => ({
            id: p.id,
            units: p.units as number | "",
        })),
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((data) => {
            const cleaned = cleanNumbers(data);
            if (!canViewFinancials) {
                delete (cleaned as Record<string, unknown>).gmv;
                delete (cleaned as Record<string, unknown>).ad_spend;
            }
            return {
                ...cleaned,
                products: data.products.map((p) => ({
                    id: p.id,
                    units: p.units === "" ? 0 : p.units,
                })),
            };
        });
        const opts = { preserveScroll: true, onSuccess: () => onClose() };
        if (session) {
            form.put(`/sales-analytics/live/${session.id}`, opts);
        } else {
            form.post("/sales-analytics/live", opts);
        }
    };

    const err = form.errors as Record<string, string | undefined>;

    return (
        <Modal
            title={session ? "Ubah Sesi Live" : "Catat Sesi Live"}
            icon={<Radio className="h-4 w-4 text-navy" />}
            onClose={onClose}
            onSubmit={submit}
            wide
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div>
                    <label className={labelCls}>Nama host</label>
                    <input
                        required
                        value={form.data.host_name}
                        onChange={(e) =>
                            form.setData("host_name", e.target.value)
                        }
                        className={inputCls}
                        placeholder="mis. Rina"
                    />
                    {err.host_name && (
                        <p className="mt-0.5 text-[11px] text-danger">
                            {err.host_name}
                        </p>
                    )}
                </div>
                <div>
                    <label className={labelCls}>Platform</label>
                    <select
                        value={form.data.platform}
                        onChange={(e) =>
                            form.setData("platform", e.target.value)
                        }
                        className={inputCls}
                    >
                        <option value="tiktok">TikTok Live</option>
                        <option value="shopee">Shopee Live</option>
                        <option value="instagram">Instagram Live</option>
                    </select>
                </div>
                <div>
                    <label className={labelCls}>Judul / tema (opsional)</label>
                    <input
                        value={form.data.title}
                        onChange={(e) => form.setData("title", e.target.value)}
                        className={inputCls}
                        placeholder="mis. Promo Payday"
                    />
                </div>
                <div>
                    <label className={labelCls}>Mulai (WIB)</label>
                    <input
                        type="datetime-local"
                        required
                        value={form.data.started_at}
                        onChange={(e) =>
                            form.setData("started_at", e.target.value)
                        }
                        className={inputCls}
                    />
                </div>
                <div>
                    <label className={labelCls}>Selesai (WIB)</label>
                    <input
                        type="datetime-local"
                        required
                        value={form.data.ended_at}
                        onChange={(e) =>
                            form.setData("ended_at", e.target.value)
                        }
                        className={inputCls}
                    />
                    {err.ended_at && (
                        <p className="mt-0.5 text-[11px] text-danger">
                            Waktu selesai harus setelah waktu mulai.
                        </p>
                    )}
                </div>
                <NumberField
                    label="Total views Live"
                    value={form.data.views_total}
                    onChange={(v) => form.setData("views_total", v)}
                />
                <NumberField
                    label="Penonton unik (UV)"
                    value={form.data.unique_viewers}
                    onChange={(v) => {
                        form.setData("unique_viewers", v);
                        form.setData("viewers_total", v);
                    }}
                />
                <NumberField
                    label="Puncak penonton"
                    value={form.data.peak_viewers}
                    onChange={(v) => form.setData("peak_viewers", v)}
                />
                <NumberField
                    label="Rata-rata tonton (detik)"
                    value={form.data.avg_watch_seconds}
                    onChange={(v) => form.setData("avg_watch_seconds", v)}
                />
                <NumberField
                    label="Klik produk / keranjang"
                    value={form.data.product_clicks}
                    onChange={(v) => form.setData("product_clicks", v)}
                />
                <NumberField
                    label="Jumlah pesanan"
                    value={form.data.orders_count}
                    onChange={(v) => form.setData("orders_count", v)}
                />
                <NumberField
                    label="Pembeli unik"
                    value={form.data.buyers_count}
                    onChange={(v) => form.setData("buyers_count", v)}
                />
                <NumberField
                    label="Unit terjual (pcs)"
                    value={form.data.units_sold}
                    onChange={(v) => form.setData("units_sold", v)}
                />
                <NumberField
                    label="Follower baru"
                    value={form.data.new_followers}
                    onChange={(v) => form.setData("new_followers", v)}
                />
                <NumberField
                    label="Likes Live"
                    value={form.data.likes_count}
                    onChange={(v) => form.setData("likes_count", v)}
                />
                <NumberField
                    label="Komentar Live"
                    value={form.data.comments_count}
                    onChange={(v) => form.setData("comments_count", v)}
                />
                <NumberField
                    label="Share Live"
                    value={form.data.shares_count}
                    onChange={(v) => form.setData("shares_count", v)}
                />
                {canViewFinancials && (
                    <>
                        <NumberField
                            label="GMV Live (Rp)"
                            value={form.data.gmv}
                            onChange={(v) => form.setData("gmv", v)}
                            hint="Hanya terlihat oleh Owner"
                        />
                        <NumberField
                            label="Biaya iklan Live (Rp)"
                            value={form.data.ad_spend}
                            onChange={(v) => form.setData("ad_spend", v)}
                            hint="Hanya terlihat oleh Owner"
                        />
                    </>
                )}
            </div>

            <ProductPicker
                options={skuOptions}
                value={form.data.products}
                onChange={(v) => form.setData("products", v)}
            />

            <div>
                <label className={labelCls}>Catatan evaluasi (opsional)</label>
                <textarea
                    rows={2}
                    value={form.data.notes}
                    onChange={(e) => form.setData("notes", e.target.value)}
                    className={inputCls}
                    placeholder="mis. Penonton naik setelah giveaway menit ke-20"
                />
            </div>

            <FormActions
                processing={form.processing}
                onClose={onClose}
                label={session ? "Simpan Perubahan" : "Simpan Sesi Live"}
            />
        </Modal>
    );
}

export function ContentPostModal({
    post,
    skuOptions,
    pillars,
    canViewFinancials,
    onClose,
}: {
    post: ContentPostRow | null;
    skuOptions: SkuOption[];
    pillars: PillarOption[];
    canViewFinancials: boolean;
    onClose: () => void;
}) {
    const form = useForm({
        title: post?.title ?? "",
        url: post?.url ?? "",
        platform: post?.platform ?? "tiktok",
        pillar: post?.pillar ?? pillars[0]?.value ?? "edukasi",
        posted_at: toWibInput(post?.posted_at ?? new Date().toISOString()),
        views: (post?.views ?? "") as number | "",
        likes: (post?.likes ?? "") as number | "",
        comments: (post?.comments ?? "") as number | "",
        shares: (post?.shares ?? "") as number | "",
        product_clicks: (post?.product_clicks ?? "") as number | "",
        orders_count: (post?.orders_count ?? "") as number | "",
        units_sold: (post?.units_sold ?? "") as number | "",
        gmv: (post?.gmv ?? "") as number | "",
        ad_spend: (post?.ad_spend ?? "") as number | "",
        notes: post?.notes ?? "",
        products: (post?.products ?? []).map((p) => ({
            id: p.id,
            units: p.units as number | "",
        })),
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((data) => {
            const cleaned = cleanNumbers(data);
            if (!canViewFinancials) {
                delete (cleaned as Record<string, unknown>).gmv;
                delete (cleaned as Record<string, unknown>).ad_spend;
            }
            return {
                ...cleaned,
                url: data.url.trim() === "" ? null : data.url.trim(),
                products: data.products.map((p) => ({
                    id: p.id,
                    units: p.units === "" ? 0 : p.units,
                })),
            };
        });
        const opts = { preserveScroll: true, onSuccess: () => onClose() };
        if (post) {
            form.put(`/sales-analytics/content/${post.id}`, opts);
        } else {
            form.post("/sales-analytics/content", opts);
        }
    };

    const err = form.errors as Record<string, string | undefined>;

    return (
        <Modal
            title={post ? "Ubah Konten" : "Catat Konten Video"}
            icon={<Video className="h-4 w-4 text-navy" />}
            onClose={onClose}
            onSubmit={submit}
            wide
        >
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <div className="sm:col-span-2">
                    <label className={labelCls}>Judul / hook video</label>
                    <input
                        required
                        value={form.data.title}
                        onChange={(e) => form.setData("title", e.target.value)}
                        className={inputCls}
                        placeholder="mis. 3 kesalahan pakai sunscreen"
                    />
                </div>
                <div>
                    <label className={labelCls}>Tanggal tayang (WIB)</label>
                    <input
                        type="datetime-local"
                        required
                        value={form.data.posted_at}
                        onChange={(e) =>
                            form.setData("posted_at", e.target.value)
                        }
                        className={inputCls}
                    />
                </div>
                <div className="sm:col-span-2">
                    <label className={labelCls}>Link video (opsional)</label>
                    <input
                        type="url"
                        value={form.data.url}
                        onChange={(e) => form.setData("url", e.target.value)}
                        className={inputCls}
                        placeholder="https://www.tiktok.com/@junso/video/…"
                    />
                    {err.url && (
                        <p className="mt-0.5 text-[11px] text-danger">
                            {err.url}
                        </p>
                    )}
                </div>
                <div>
                    <label className={labelCls}>Platform</label>
                    <select
                        value={form.data.platform}
                        onChange={(e) =>
                            form.setData("platform", e.target.value)
                        }
                        className={inputCls}
                    >
                        <option value="tiktok">TikTok</option>
                        <option value="instagram">Instagram Reels</option>
                        <option value="shopee">Shopee Video</option>
                        <option value="youtube">YouTube Shorts</option>
                    </select>
                </div>
                <div>
                    <label className={labelCls}>Pilar konten</label>
                    <select
                        value={form.data.pillar}
                        onChange={(e) => form.setData("pillar", e.target.value)}
                        className={inputCls}
                    >
                        {pillars.map((p) => (
                            <option key={p.value} value={p.value}>
                                {p.label}
                            </option>
                        ))}
                    </select>
                </div>
                <NumberField
                    label="Views"
                    value={form.data.views}
                    onChange={(v) => form.setData("views", v)}
                />
                <NumberField
                    label="Likes"
                    value={form.data.likes}
                    onChange={(v) => form.setData("likes", v)}
                />
                <NumberField
                    label="Komentar"
                    value={form.data.comments}
                    onChange={(v) => form.setData("comments", v)}
                />
                <NumberField
                    label="Share"
                    value={form.data.shares}
                    onChange={(v) => form.setData("shares", v)}
                />
                <NumberField
                    label="Klik produk / keranjang"
                    value={form.data.product_clicks}
                    onChange={(v) => form.setData("product_clicks", v)}
                />
                <NumberField
                    label="Jumlah pesanan"
                    value={form.data.orders_count}
                    onChange={(v) => form.setData("orders_count", v)}
                />
                <NumberField
                    label="Unit terjual (pcs)"
                    value={form.data.units_sold}
                    onChange={(v) => form.setData("units_sold", v)}
                />
                {canViewFinancials && (
                    <>
                        <NumberField
                            label="GMV konten (Rp)"
                            value={form.data.gmv}
                            onChange={(v) => form.setData("gmv", v)}
                            hint="Hanya terlihat oleh Owner"
                        />
                        <NumberField
                            label="Biaya boost / iklan (Rp)"
                            value={form.data.ad_spend}
                            onChange={(v) => form.setData("ad_spend", v)}
                            hint="Hanya terlihat oleh Owner"
                        />
                    </>
                )}
            </div>

            <ProductPicker
                options={skuOptions}
                value={form.data.products}
                onChange={(v) => form.setData("products", v)}
            />

            <div>
                <label className={labelCls}>Catatan (opsional)</label>
                <textarea
                    rows={2}
                    value={form.data.notes}
                    onChange={(e) => form.setData("notes", e.target.value)}
                    className={inputCls}
                />
            </div>

            <FormActions
                processing={form.processing}
                onClose={onClose}
                label={post ? "Simpan Perubahan" : "Simpan Konten"}
            />
        </Modal>
    );
}

export function ImportModal({
    canViewFinancials,
    onClose,
}: {
    canViewFinancials: boolean;
    onClose: () => void;
}) {
    const form = useForm<{ type: "live" | "content"; file: File | null }>({
        type: "live",
        file: null,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/sales-analytics/import", {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <Modal
            title="Impor Excel Live atau Konten"
            icon={<FileSpreadsheet className="h-4 w-4 text-navy" />}
            onClose={onClose}
            onSubmit={submit}
        >
            <div className="grid grid-cols-2 gap-1.5">
                {(
                    [
                        { key: "live", label: "Sesi Live" },
                        { key: "content", label: "Konten Video" },
                    ] as const
                ).map((t) => (
                    <button
                        key={t.key}
                        type="button"
                        onClick={() => form.setData("type", t.key)}
                        className={`rounded-xl border px-3 py-2 text-xs font-semibold ${
                            form.data.type === t.key
                                ? "border-navy bg-navy text-white"
                                : "border-border-subtle text-text-muted hover:text-text-primary"
                        }`}
                    >
                        {t.label}
                    </button>
                ))}
            </div>

            <div className="rounded-xl border border-border-subtle bg-surface-muted/50 p-3 text-xs leading-relaxed text-text-muted">
                <p>
                    Bisa pakai <b>template Junso</b> atau langsung file ekspor{" "}
                    <b>TikTok Seller Center</b>. Kolom dikenali otomatis (mis.
                    Penonton/Viewers, Pesanan/Orders, Unit Terjual/Items sold).
                </p>
                <p className="mt-1.5">
                    Kolom <b>SKU</b> diisi format{" "}
                    <code className="rounded bg-surface px-1">
                        JUNSOSS:30;JUNSOFW:15
                    </code>{" "}
                    (kode SKU : pcs). Baris yang sudah pernah diimpor otomatis
                    dilewati.
                </p>
                {!canViewFinancials && (
                    <p className="mt-1.5">
                        Kolom rupiah seperti GMV dan biaya iklan diabaikan untuk
                        akun Karyawan.
                    </p>
                )}
                <a
                    href={`/sales-analytics/template/${form.data.type}`}
                    className="mt-2 inline-flex items-center gap-1 font-semibold text-navy hover:underline"
                >
                    <Download className="h-3.5 w-3.5" />
                    Unduh template{" "}
                    {form.data.type === "live" ? "Live" : "Konten"}
                </a>
            </div>

            <div>
                <label className={labelCls}>File Excel atau CSV</label>
                <input
                    type="file"
                    required
                    accept=".xlsx,.csv,text/csv"
                    onChange={(e) =>
                        form.setData("file", e.target.files?.[0] ?? null)
                    }
                    className="block w-full text-xs text-text-muted file:mr-3 file:rounded-lg file:border-0 file:bg-surface-muted file:px-3 file:py-2 file:text-xs file:font-semibold file:text-text-primary"
                />
                {form.errors.file && (
                    <p className="mt-0.5 text-[11px] text-danger">
                        {form.errors.file}
                    </p>
                )}
            </div>

            <FormActions
                processing={form.processing}
                onClose={onClose}
                label="Impor Sekarang"
            />
        </Modal>
    );
}

export function CreateTaskModal({
    initial,
    assignees,
    onClose,
}: {
    initial: { title: string; description: string; area: string };
    assignees: Array<{ id: number; name: string }>;
    onClose: () => void;
}) {
    const form = useForm({
        title: initial.title.slice(0, 180),
        description: initial.description,
        area: initial.area,
        assigned_to: "" as string,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            assigned_to:
                data.assigned_to === "" ? null : Number(data.assigned_to),
        }));
        form.post("/sales-analytics/tasks", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <Modal
            title="Jadikan Tugas (NOT)"
            icon={<ClipboardCheck className="h-4 w-4 text-navy" />}
            onClose={onClose}
            onSubmit={submit}
        >
            <div>
                <label className={labelCls}>Judul tugas</label>
                <input
                    required
                    value={form.data.title}
                    onChange={(e) => form.setData("title", e.target.value)}
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls}>Arahan</label>
                <textarea
                    rows={3}
                    value={form.data.description}
                    onChange={(e) =>
                        form.setData("description", e.target.value)
                    }
                    className={inputCls}
                />
            </div>
            <div>
                <label className={labelCls}>Ditugaskan ke</label>
                <select
                    value={form.data.assigned_to}
                    onChange={(e) =>
                        form.setData("assigned_to", e.target.value)
                    }
                    className={inputCls}
                >
                    <option value="">Semua karyawan</option>
                    {assignees.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.name}
                        </option>
                    ))}
                </select>
            </div>
            <FormActions
                processing={form.processing}
                onClose={onClose}
                label="Buat Tugas"
            />
        </Modal>
    );
}

export function confirmDelete(url: string, label: string) {
    if (
        window.confirm(
            `Hapus ${label}? Data yang dihapus tidak bisa dikembalikan.`,
        )
    ) {
        router.delete(url, { preserveScroll: true });
    }
}
