import { Head, router, useForm, usePage } from "@inertiajs/react";
import {
    ArrowDown,
    ArrowUp,
    Download,
    ExternalLink,
    Image as ImageIcon,
    Plus,
    Printer,
    RefreshCw,
    Search,
    Trash2,
    TriangleAlert,
} from "lucide-react";
import { useCallback, useEffect, useState } from "react";
import type { FormEvent, ReactNode } from "react";
import { SidePanel } from "@/components/side-panel";
import { PageHeader, Tabs, btn } from "@/components/ui";
import { formatDateTime, formatRupiah } from "@/lib/format";
import type { SharedProps } from "@/types";

type TabKey =
    | "pesanan"
    | "produk"
    | "skin-club"
    | "member"
    | "voucher"
    | "testimoni"
    | "halaman"
    | "pengaturan";

type Meta = { current_page: number; last_page: number; total: number };
type Option = { value: string; label: string };
type Summary = {
    awaiting_payment: number;
    awaiting_verification: number;
    processing: number;
    shipped: number;
    memberships_pending: number;
    memberships_active: number;
};

type OrderRow = {
    id: number;
    order_number: string;
    customer: string | null;
    status: string;
    status_label: string;
    payment_gateway: string | null;
    proof_status: string | null;
    total: number;
    airwaybill_number: string | null;
    created_at: string | null;
};
type MembershipRow = {
    id: number;
    name: string | null;
    email: string | null;
    member_no: string | null;
    status: string;
    status_label: string;
    payment_gateway: string | null;
    applied_at: string | null;
    expires_at: string | null;
};
type MemberRow = {
    id: number;
    name: string;
    email: string;
    orders_count: number;
    points_balance: number;
    member_no: string | null;
    membership_status: string | null;
    joined_at: string | null;
};
type VoucherBatch = {
    id: number;
    name: string;
    amount: number;
    min_purchase: number;
    expires_on: string | null;
    is_expired: boolean;
    is_active: boolean;
    total_count?: number;
    used_count?: number;
};
type Testimonial = {
    id: number;
    author: string;
    product_caption: string | null;
    quote: string;
    sort_order: number;
    is_active: boolean;
    before_path: string | null;
    before_url: string | null;
    after_path: string | null;
    after_url: string | null;
};
type PageRow = {
    id: number;
    title: string;
    slug: string;
    is_active: boolean;
    url: string;
    updated_at: string | null;
};
type PageBlock = {
    type: "heading" | "paragraph" | "image" | "button";
    text?: string | null;
    level?: number | null;
    alt?: string | null;
    label?: string | null;
    url?: string | null;
    path?: string | null;
    file?: File | null;
    preview?: string | null;
};
type SettingsData = {
    settings: Record<string, unknown>;
    secret_filled: Record<string, boolean>;
    branding: {
        name: string | null;
        logo_url: string | null;
        favicon_url: string | null;
        seo_title: string | null;
        seo_meta_description: string | null;
        share_image_url: string | null;
    };
    hero_banners: Array<{ image_path: string; image_url: string; link: string }>;
};

type PageProps = SharedProps & {
    tab: TabKey;
    filters: { status: string; q: string; page: number };
    summary: Summary | null;
    data: Record<string, unknown> | null;
    bridgeError: string | null;
};

const BASE = "/website-admin";
const card =
    "min-w-0 rounded-[10px] border border-border-subtle bg-surface p-4 sm:p-5 lg:p-6";
const input =
    "h-11 w-full min-w-0 rounded-lg border border-border-subtle bg-surface px-3 text-base text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:h-9 sm:text-[13.5px]";
const textarea =
    "w-full min-w-0 rounded-lg border border-border-subtle bg-surface px-3 py-2 text-base text-text-primary outline-none transition-colors duration-150 focus:border-navy focus:ring-2 focus:ring-navy/10 sm:text-[13.5px]";
const label = "mb-1.5 block text-[13px] font-medium text-text-primary";

const ORDER_BADGE: Record<string, string> = {
    menunggu_pembayaran: "border border-amber-200 bg-amber-50 text-amber-800",
    menunggu_verifikasi: "border border-indigo-200 bg-indigo-50 text-navy",
    diproses: "border border-sky-200 bg-sky-50 text-sky-800",
    dikirim: "border border-indigo-200 bg-indigo-50 text-indigo-800",
    selesai: "border border-emerald-200 bg-emerald-50 text-emerald-800",
    dibatalkan: "border border-rose-200 bg-rose-50 text-rose-800",
};
const MEMBERSHIP_BADGE: Record<string, string> = {
    pending: "bg-amber-50 text-amber-800",
    active: "bg-emerald-50 text-emerald-800",
    expired: "bg-slate-100 text-slate-700",
    rejected: "bg-rose-50 text-rose-800",
};

function Badge({ tone, children }: { tone?: string; children: ReactNode }) {
    return (
        <span
            className={`inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-semibold ${tone ?? "bg-surface-muted text-text-muted"}`}
        >
            {children}
        </span>
    );
}

function go(params: Record<string, string | number | undefined>) {
    const clean: Record<string, string | number> = {};
    Object.entries(params).forEach(([k, v]) => {
        if (v !== undefined && v !== "") clean[k] = v;
    });
    router.get(BASE, clean, { preserveScroll: true, preserveState: false });
}

async function fetchJson<T>(url: string): Promise<T> {
    const res = await fetch(url, {
        headers: { Accept: "application/json" },
        credentials: "same-origin",
    });
    const body = (await res.json().catch(() => ({}))) as T & {
        message?: string;
    };
    if (!res.ok) {
        throw new Error(body.message ?? "Gagal memuat data dari junso.id.");
    }
    return body;
}

function useDetail<T>(url: string | null) {
    const [data, setData] = useState<T | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const load = useCallback(() => {
        if (!url) return;
        setLoading(true);
        setError(null);
        fetchJson<T>(url)
            .then(setData)
            .catch((e: Error) => setError(e.message))
            .finally(() => setLoading(false));
    }, [url]);
    useEffect(() => {
        setData(null);
        load();
    }, [load]);
    return { data, error, loading, reload: load };
}

const inFlightActions = new Set<string>();

/** Kirim aksi ke CRM; cegah kirim ganda untuk URL yang sama dan muat ulang daftar/panel. */
function postAction(
    url: string,
    data: Record<string, unknown>,
    onDone?: () => void,
) {
    if (inFlightActions.has(url)) return;
    inFlightActions.add(url);
    router.post(url, data as never, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => onDone?.(),
        onFinish: () => {
            inFlightActions.delete(url);
        },
    });
}

function Pager({ meta, onPage }: { meta?: Meta; onPage: (p: number) => void }) {
    if (!meta || meta.last_page <= 1) return null;
    return (
        <div className="flex flex-col gap-2.5 pt-3 text-xs text-text-muted sm:flex-row sm:items-center sm:justify-between">
            <span>
                Halaman {meta.current_page} dari {meta.last_page} · {meta.total}{" "}
                data
            </span>
            <div className="grid grid-cols-2 gap-2 sm:flex">
                <button
                    type="button"
                    className={btn.secondary}
                    disabled={meta.current_page <= 1}
                    onClick={() => onPage(meta.current_page - 1)}
                >
                    Sebelumnya
                </button>
                <button
                    type="button"
                    className={btn.secondary}
                    disabled={meta.current_page >= meta.last_page}
                    onClick={() => onPage(meta.current_page + 1)}
                >
                    Berikutnya
                </button>
            </div>
        </div>
    );
}

function Empty({ text }: { text: string }) {
    return (
        <p className="rounded-xl border border-dashed border-border-subtle px-4 py-8 text-center text-[13px] text-text-muted">
            {text}
        </p>
    );
}

function PanelState({
    loading,
    error,
}: {
    loading: boolean;
    error: string | null;
}) {
    if (error)
        return (
            <p className="rounded-xl bg-rose-50 px-3 py-2 text-[13px] text-rose-800">
                {error}
            </p>
        );
    if (loading)
        return <p className="text-[13px] text-text-muted">Memuat dari junso.id...</p>;
    return null;
}

function SearchBox({
    value,
    placeholder,
    onSubmit,
}: {
    value: string;
    placeholder: string;
    onSubmit: (q: string) => void;
}) {
    const [q, setQ] = useState(value);
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                onSubmit(q.trim());
            }}
            className="relative w-full sm:w-64"
        >
            <Search className="pointer-events-none absolute top-1/2 left-3 h-3.5 w-3.5 -translate-y-1/2 text-text-muted" />
            <input
                type="search"
                value={q}
                onChange={(e) => setQ(e.target.value)}
                placeholder={placeholder}
                className={`${input} pl-8`}
            />
        </form>
    );
}

function ReasonAction({
    buttonLabel,
    placeholder,
    required,
    danger,
    onConfirm,
}: {
    buttonLabel: string;
    placeholder: string;
    required?: boolean;
    danger?: boolean;
    onConfirm: (reason: string) => void;
}) {
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState("");
    if (!open) {
        return (
            <button
                type="button"
                className={danger ? btn.danger : btn.secondary}
                onClick={() => setOpen(true)}
            >
                {buttonLabel}
            </button>
        );
    }
    return (
        <div className="w-full space-y-2 rounded-xl border border-border-subtle p-3">
            <textarea
                className={textarea}
                rows={2}
                value={reason}
                onChange={(e) => setReason(e.target.value)}
                placeholder={placeholder}
                maxLength={255}
            />
            <div className="flex gap-2">
                <button
                    type="button"
                    className={danger ? btn.danger : btn.primary}
                    disabled={required && reason.trim() === ""}
                    onClick={() => {
                        onConfirm(reason.trim());
                        setOpen(false);
                        setReason("");
                    }}
                >
                    {buttonLabel}
                </button>
                <button
                    type="button"
                    className={btn.ghost}
                    onClick={() => setOpen(false)}
                >
                    Batal
                </button>
            </div>
        </div>
    );
}

function Row({ k, v }: { k: string; v: ReactNode }) {
    return (
        <div className="flex justify-between gap-3 py-1 text-[13px]">
            <span className="text-text-muted">{k}</span>
            <span className="text-right font-medium text-text-primary">{v}</span>
        </div>
    );
}

// ------------------------------------------------------------------ Pesanan

type OrderDetail = {
    order: {
        id: number;
        order_number: string;
        status: string;
        status_label: string;
        next_statuses: string[];
        payment_gateway: string | null;
        subtotal: number;
        member_discount: number;
        voucher_code: string | null;
        voucher_discount: number;
        shipping_cost: number;
        total: number;
        payment_deadline_at: string | null;
        shipping_service: string | null;
        airwaybill_number: string | null;
        shipping_status: string | null;
        cancel_reason: string | null;
        created_at: string | null;
        customer: { name: string | null; email: string | null };
        shipping_address: Record<string, string | null>;
        items: Array<{
            product_name: string;
            variant_name: string | null;
            sku: string;
            qty: number;
            price: number;
            line_total: number;
        }>;
        payment_proofs: Array<{
            id: number;
            status: string;
            status_label: string;
            original_name: string | null;
            rejection_reason: string | null;
            uploaded_at: string | null;
            is_image: boolean;
        }>;
        tracking: Array<Record<string, unknown>>;
    };
};

function OrdersTab({
    data,
    filters,
}: {
    data: { data: OrderRow[]; meta: Meta; statuses: Option[] };
    filters: PageProps["filters"];
}) {
    const [openId, setOpenId] = useState<number | null>(null);
    const statuses = [{ value: "", label: "Semua status" }, ...data.statuses];
    return (
        <section className={card}>
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <select
                    className={`${input} sm:w-56`}
                    value={filters.status}
                    onChange={(e) =>
                        go({ tab: "pesanan", status: e.target.value || "semua", q: filters.q })
                    }
                    aria-label="Saring status"
                >
                    {statuses.map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.label}
                        </option>
                    ))}
                </select>
                <SearchBox
                    value={filters.q}
                    placeholder="Cari nomor pesanan atau nama"
                    onSubmit={(q) => go({ tab: "pesanan", status: filters.status || "semua", q })}
                />
            </div>
            {data.data.length === 0 ? (
                <Empty text="Tidak ada pesanan dengan status ini." />
            ) : (
                <div className="divide-y divide-border-subtle">
                    {data.data.map((o) => (
                        <button
                            key={o.id}
                            type="button"
                            onClick={() => setOpenId(o.id)}
                            className="flex w-full flex-wrap items-center gap-x-3 gap-y-1 py-2.5 text-left hover:bg-surface-muted/50"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block text-[13px] font-semibold text-text-primary">
                                    #{o.order_number}
                                </span>
                                <span className="block text-xs text-text-muted">
                                    {o.customer ?? "Pelanggan"} ·{" "}
                                    {formatDateTime(o.created_at)}
                                </span>
                            </span>
                            {o.payment_gateway && (
                                <Badge>Bayar otomatis</Badge>
                            )}
                            <Badge tone={ORDER_BADGE[o.status]}>{o.status_label}</Badge>
                            <span className="w-28 text-right text-[13px] font-semibold tabular-nums">
                                {formatRupiah(o.total)}
                            </span>
                        </button>
                    ))}
                </div>
            )}
            <Pager
                meta={data.meta}
                onPage={(page) =>
                    go({ tab: "pesanan", status: filters.status || "semua", q: filters.q, page })
                }
            />
            {openId !== null && (
                <OrderPanel id={openId} onClose={() => setOpenId(null)} />
            )}
        </section>
    );
}

function OrderPanel({ id, onClose }: { id: number; onClose: () => void }) {
    const { auth } = usePage<SharedProps>().props;
    const canOpenOrders = auth.user?.role !== "administrator";
    const { data, error, loading, reload } = useDetail<OrderDetail>(
        `${BASE}/detail/pesanan/${id}`,
    );
    const o = data?.order;
    const after = () => {
        reload();
        router.reload({ only: ["data", "summary"] });
    };
    const send = (path: string, extra: Record<string, unknown> = {}) =>
        postAction(`${BASE}/orders/${id}/${path}`, { order_number: o?.order_number, ...extra }, after);
    const canCancel =
        o !== undefined &&
        ["menunggu_pembayaran", "menunggu_verifikasi", "diproses"].includes(o.status);

    return (
        <SidePanel
            title={o ? `Pesanan #${o.order_number}` : "Pesanan website"}
            description={o?.status_label}
            onClose={onClose}
            width="36rem"
        >
            <div className="space-y-4">
                <PanelState loading={loading && !o} error={error} />
                {o && (
                    <>
                        <div className="flex flex-wrap gap-2">
                            {o.status === "menunggu_verifikasi" && (
                                <>
                                    <button
                                        type="button"
                                        className={btn.primary}
                                        onClick={() => send("accept")}
                                    >
                                        Terima pembayaran
                                    </button>
                                    <ReasonAction
                                        buttonLabel="Tolak pembayaran"
                                        placeholder="Alasan penolakan, dikirim ke pelanggan. Contoh: nominal tidak sesuai"
                                        required
                                        danger
                                        onConfirm={(reason) => send("reject", { reason })}
                                    />
                                </>
                            )}
                            {o.next_statuses.includes("selesai") && (
                                <button
                                    type="button"
                                    className={btn.primary}
                                    onClick={() => send("complete")}
                                >
                                    Tandai selesai
                                </button>
                            )}
                            {o.status === "diproses" && canOpenOrders && (
                                <a
                                    href={`/orders?search=${encodeURIComponent(o.order_number)}`}
                                    className={btn.secondary}
                                >
                                    Buat resi di halaman Pesanan
                                </a>
                            )}
                            {o.airwaybill_number && (
                                <a
                                    href={`${BASE}/orders/${o.id}/label`}
                                    target="_blank"
                                    rel="noreferrer"
                                    className={btn.secondary}
                                >
                                    <Printer /> Cetak label
                                </a>
                            )}
                            {canCancel && (
                                <ReasonAction
                                    buttonLabel="Batalkan pesanan"
                                    placeholder="Alasan pembatalan. Stok di website dikembalikan."
                                    danger
                                    onConfirm={(reason) => send("cancel", { reason })}
                                />
                            )}
                        </div>

                        {o.payment_proofs.length > 0 && (
                            <div className="space-y-2">
                                <h3 className="text-xs font-semibold tracking-wide text-text-muted uppercase">
                                    Bukti transfer
                                </h3>
                                {o.payment_proofs.map((p) => {
                                    const url = `${BASE}/orders/${o.id}/proof/${p.id}`;
                                    return (
                                        <div
                                            key={p.id}
                                            className="rounded-xl border border-border-subtle p-2"
                                        >
                                            <div className="mb-2 flex items-center justify-between gap-2 text-xs">
                                                <Badge>{p.status_label}</Badge>
                                                <span className="text-text-muted">
                                                    {formatDateTime(p.uploaded_at)}
                                                </span>
                                            </div>
                                            {p.is_image ? (
                                                <a href={url} target="_blank" rel="noreferrer">
                                                    <img
                                                        src={url}
                                                        alt="Bukti transfer"
                                                        className="max-h-80 w-full rounded-lg bg-surface-muted object-contain"
                                                    />
                                                </a>
                                            ) : (
                                                <a
                                                    href={url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className={btn.secondary}
                                                >
                                                    <ExternalLink /> Buka {p.original_name ?? "file"}
                                                </a>
                                            )}
                                            {p.rejection_reason && (
                                                <p className="mt-1 text-xs text-rose-700">
                                                    Ditolak: {p.rejection_reason}
                                                </p>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        )}

                        <div>
                            <h3 className="mb-1 text-xs font-semibold tracking-wide text-text-muted uppercase">
                                Barang
                            </h3>
                            {o.items.map((it, i) => (
                                <Row
                                    key={i}
                                    k={`${it.qty} × ${it.product_name}${it.variant_name ? `, ${it.variant_name}` : ""}`}
                                    v={formatRupiah(it.line_total)}
                                />
                            ))}
                            <div className="mt-1 border-t border-border-subtle pt-1">
                                <Row k="Subtotal" v={formatRupiah(o.subtotal)} />
                                {o.member_discount > 0 && (
                                    <Row k="Diskon member" v={`- ${formatRupiah(o.member_discount)}`} />
                                )}
                                {o.voucher_discount > 0 && (
                                    <Row
                                        k={`Voucher ${o.voucher_code ?? ""}`}
                                        v={`- ${formatRupiah(o.voucher_discount)}`}
                                    />
                                )}
                                <Row k="Ongkir" v={formatRupiah(o.shipping_cost)} />
                                <Row k="Total" v={formatRupiah(o.total)} />
                            </div>
                        </div>

                        <div>
                            <h3 className="mb-1 text-xs font-semibold tracking-wide text-text-muted uppercase">
                                Pengiriman
                            </h3>
                            <p className="text-[13px] text-text-primary">
                                {o.shipping_address.recipient_name} · {o.shipping_address.phone}
                            </p>
                            <p className="text-[13px] text-text-muted">
                                {o.shipping_address.address_line}, {o.shipping_address.district},{" "}
                                {o.shipping_address.city}, {o.shipping_address.province}{" "}
                                {o.shipping_address.postal_code}
                            </p>
                            {o.airwaybill_number && (
                                <Row k="Resi" v={`${o.airwaybill_number} · ${o.shipping_status ?? "-"}`} />
                            )}
                            {o.payment_deadline_at && o.status === "menunggu_pembayaran" && (
                                <Row k="Batas bayar" v={formatDateTime(o.payment_deadline_at)} />
                            )}
                            {o.cancel_reason && <Row k="Alasan batal" v={o.cancel_reason} />}
                        </div>
                    </>
                )}
            </div>
        </SidePanel>
    );
}

// --------------------------------------------------------------- Skin Club

type MembershipDetail = {
    membership: MembershipRow & {
        tier: string | null;
        phone: string | null;
        address: string | null;
        shipping_city: string | null;
        shipping_province: string | null;
        skin_type: string | null;
        goals: string[];
        interest: string | null;
        birthdate: string | null;
        started_at: string | null;
        admin_note: string | null;
    };
};

function SkinClubTab({
    data,
    filters,
}: {
    data: { data: MembershipRow[]; meta: Meta; statuses: Option[] };
    filters: PageProps["filters"];
}) {
    const [openId, setOpenId] = useState<number | null>(null);
    return (
        <section className={card}>
            <div className="mb-3">
                <select
                    className={`${input} sm:w-56`}
                    value={filters.status}
                    onChange={(e) => go({ tab: "skin-club", status: e.target.value })}
                    aria-label="Saring status"
                >
                    <option value="">Semua status</option>
                    {data.statuses.map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.label}
                        </option>
                    ))}
                </select>
            </div>
            {data.data.length === 0 ? (
                <Empty text="Belum ada pendaftaran Skin Club dengan status ini." />
            ) : (
                <div className="divide-y divide-border-subtle">
                    {data.data.map((m) => (
                        <button
                            key={m.id}
                            type="button"
                            onClick={() => setOpenId(m.id)}
                            className="flex w-full flex-wrap items-center gap-x-3 gap-y-1 py-2.5 text-left hover:bg-surface-muted/50"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block text-[13px] font-semibold text-text-primary">
                                    {m.name ?? "Pendaftar"}
                                </span>
                                <span className="block text-xs text-text-muted">
                                    {m.member_no ? `No. ${m.member_no} · ` : ""}Daftar{" "}
                                    {formatDateTime(m.applied_at)}
                                </span>
                            </span>
                            <Badge tone={MEMBERSHIP_BADGE[m.status]}>{m.status_label}</Badge>
                        </button>
                    ))}
                </div>
            )}
            <Pager
                meta={data.meta}
                onPage={(page) => go({ tab: "skin-club", status: filters.status, page })}
            />
            {openId !== null && (
                <MembershipPanel id={openId} onClose={() => setOpenId(null)} />
            )}
        </section>
    );
}

function MembershipPanel({ id, onClose }: { id: number; onClose: () => void }) {
    const { data, error, loading, reload } = useDetail<MembershipDetail>(
        `${BASE}/detail/skin-club/${id}`,
    );
    const m = data?.membership;
    const after = () => {
        reload();
        router.reload({ only: ["data", "summary"] });
    };
    return (
        <SidePanel
            title={m?.name ?? "Skin Club"}
            description={m?.status_label}
            onClose={onClose}
        >
            <div className="space-y-4">
                <PanelState loading={loading && !m} error={error} />
                {m && (
                    <>
                        {m.status === "pending" && (
                            <div className="flex flex-wrap gap-2">
                                <button
                                    type="button"
                                    className={btn.primary}
                                    onClick={() =>
                                        postAction(`${BASE}/memberships/${id}/activate`, { name: m.name }, after)
                                    }
                                >
                                    Aktifkan dan terbitkan kartu
                                </button>
                                <ReasonAction
                                    buttonLabel="Tolak pendaftaran"
                                    placeholder="Alasan penolakan, dikirim ke pendaftar lewat email"
                                    required
                                    danger
                                    onConfirm={(reason) =>
                                        postAction(`${BASE}/memberships/${id}/reject`, { reason, name: m.name }, after)
                                    }
                                />
                            </div>
                        )}
                        {m.payment_gateway && m.status === "pending" && (
                            <p className="rounded-xl bg-sky-50 px-3 py-2 text-xs text-sky-900">
                                Pendaftar ini memakai bayar otomatis. Biasanya aktif sendiri
                                setelah iuran lunas. Tombol di atas hanya untuk kasus khusus.
                            </p>
                        )}
                        <div>
                            <Row k="Email" v={m.email ?? "-"} />
                            <Row k="Telepon" v={m.phone ?? "-"} />
                            <Row k="Nomor kartu" v={m.member_no ?? "Belum terbit"} />
                            <Row k="Kota" v={[m.shipping_city, m.shipping_province].filter(Boolean).join(", ") || "-"} />
                            <Row k="Jenis kulit" v={m.skin_type ?? "-"} />
                            <Row k="Tujuan" v={m.goals.length ? m.goals.join(", ") : "-"} />
                            <Row k="Minat" v={m.interest ?? "-"} />
                            <Row k="Tanggal lahir" v={m.birthdate ?? "-"} />
                            <Row k="Daftar" v={formatDateTime(m.applied_at)} />
                            {m.expires_at && <Row k="Berlaku sampai" v={formatDateTime(m.expires_at)} />}
                            {m.admin_note && <Row k="Catatan" v={m.admin_note} />}
                        </div>
                        {m.address && (
                            <p className="text-[13px] text-text-muted">{m.address}</p>
                        )}
                    </>
                )}
            </div>
        </SidePanel>
    );
}

// ------------------------------------------------------------------ Member

type MemberDetail = {
    member: { id: number; name: string; email: string; joined_at: string | null; points_balance: number };
    orders: Array<{ id: number; order_number: string; status_label: string; total: number; created_at: string | null }>;
    points: Array<{ id: number; type_label: string; points: number; note: string | null; created_at: string | null }>;
};

function MembersTab({
    data,
    filters,
}: {
    data: { data: MemberRow[]; meta: Meta };
    filters: PageProps["filters"];
}) {
    const [openId, setOpenId] = useState<number | null>(null);
    return (
        <section className={card}>
            <div className="mb-3">
                <SearchBox
                    value={filters.q}
                    placeholder="Cari nama atau email"
                    onSubmit={(q) => go({ tab: "member", q })}
                />
            </div>
            {data.data.length === 0 ? (
                <Empty text="Member tidak ditemukan." />
            ) : (
                <div className="divide-y divide-border-subtle">
                    {data.data.map((m) => (
                        <button
                            key={m.id}
                            type="button"
                            onClick={() => setOpenId(m.id)}
                            className="flex w-full flex-wrap items-center gap-x-3 gap-y-1 py-2.5 text-left hover:bg-surface-muted/50"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block text-[13px] font-semibold text-text-primary">
                                    {m.name}
                                </span>
                                <span className="block truncate text-xs text-text-muted">
                                    {m.email} · {m.orders_count} pesanan
                                </span>
                            </span>
                            {m.membership_status === "active" && (
                                <Badge tone={MEMBERSHIP_BADGE.active}>Skin Club</Badge>
                            )}
                            <span className="text-[13px] font-semibold tabular-nums">
                                {m.points_balance} poin
                            </span>
                        </button>
                    ))}
                </div>
            )}
            <Pager meta={data.meta} onPage={(page) => go({ tab: "member", q: filters.q, page })} />
            {openId !== null && <MemberPanel id={openId} onClose={() => setOpenId(null)} />}
        </section>
    );
}

function MemberPanel({ id, onClose }: { id: number; onClose: () => void }) {
    const { data, error, loading, reload } = useDetail<MemberDetail>(`${BASE}/detail/member/${id}`);
    const form = useForm({ points: "", note: "", name: "" });
    const m = data?.member;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, points: Number(d.points), name: m?.name ?? "" }));
        form.post(`${BASE}/members/${id}/points`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                form.reset();
                reload();
                router.reload({ only: ["data"] });
            },
        });
    };
    return (
        <SidePanel title={m?.name ?? "Member"} description={m?.email} onClose={onClose}>
            <div className="space-y-4">
                <PanelState loading={loading && !m} error={error} />
                {m && (
                    <>
                        <div className="rounded-xl bg-surface-muted/60 px-3 py-2">
                            <p className="text-xs text-text-muted">Saldo poin</p>
                            <p className="text-xl font-semibold tabular-nums">{m.points_balance}</p>
                        </div>
                        <form onSubmit={submit} className="space-y-2 rounded-xl border border-border-subtle p-3">
                            <p className="text-xs font-semibold text-text-primary">Sesuaikan poin</p>
                            <input
                                type="number"
                                className={input}
                                value={form.data.points}
                                onChange={(e) => form.setData("points", e.target.value)}
                                placeholder="Contoh: 50 untuk tambah, -20 untuk kurangi"
                                required
                            />
                            <input
                                className={input}
                                value={form.data.note}
                                onChange={(e) => form.setData("note", e.target.value)}
                                placeholder="Alasan, terlihat di riwayat poin pelanggan"
                                maxLength={255}
                                required
                            />
                            {(form.errors.points || form.errors.note) && (
                                <p className="text-xs text-rose-700">{form.errors.points ?? form.errors.note}</p>
                            )}
                            <button type="submit" className={btn.primary} disabled={form.processing}>
                                Simpan poin
                            </button>
                        </form>
                        <div>
                            <h3 className="mb-1 text-xs font-semibold tracking-wide text-text-muted uppercase">
                                Riwayat poin
                            </h3>
                            {data.points.length === 0 ? (
                                <p className="text-[13px] text-text-muted">Belum ada.</p>
                            ) : (
                                data.points.map((p) => (
                                    <Row
                                        key={p.id}
                                        k={`${formatDateTime(p.created_at)} · ${p.note ?? p.type_label}`}
                                        v={<span className={p.points < 0 ? "text-rose-700" : "text-emerald-700"}>{p.points > 0 ? `+${p.points}` : p.points}</span>}
                                    />
                                ))
                            )}
                        </div>
                        <div>
                            <h3 className="mb-1 text-xs font-semibold tracking-wide text-text-muted uppercase">
                                Pesanan terakhir
                            </h3>
                            {data.orders.length === 0 ? (
                                <p className="text-[13px] text-text-muted">Belum ada.</p>
                            ) : (
                                data.orders.map((o) => (
                                    <Row key={o.id} k={`#${o.order_number} · ${o.status_label}`} v={formatRupiah(o.total)} />
                                ))
                            )}
                        </div>
                    </>
                )}
            </div>
        </SidePanel>
    );
}

// ----------------------------------------------------------------- Voucher

type VoucherDetail = {
    data: Array<{ id: number; code: string; partner: string | null; used_at: string | null; order_number: string | null; order_status: string | null }>;
    meta: Meta;
    batch: VoucherBatch;
};

function VouchersTab({ data }: { data: { data: VoucherBatch[] } }) {
    const [openId, setOpenId] = useState<number | null>(null);
    const [creating, setCreating] = useState(false);
    return (
        <section className={card}>
            <div className="mb-3 flex justify-end">
                <button type="button" className={btn.primary} onClick={() => setCreating(true)}>
                    <Plus /> Buat batch voucher
                </button>
            </div>
            {data.data.length === 0 ? (
                <Empty text="Belum ada voucher." />
            ) : (
                <div className="divide-y divide-border-subtle">
                    {data.data.map((b) => (
                        <button
                            key={b.id}
                            type="button"
                            onClick={() => setOpenId(b.id)}
                            className="flex w-full flex-wrap items-center gap-x-3 gap-y-1 py-2.5 text-left hover:bg-surface-muted/50"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="block text-[13px] font-semibold text-text-primary">{b.name}</span>
                                <span className="block text-xs text-text-muted">
                                    Potongan {formatRupiah(b.amount)}
                                    {b.min_purchase > 0 ? ` · min. belanja ${formatRupiah(b.min_purchase)}` : ""}
                                    {b.expires_on ? ` · sampai ${b.expires_on}` : ""}
                                </span>
                            </span>
                            <Badge
                                tone={
                                    !b.is_active || b.is_expired
                                        ? "bg-slate-100 text-slate-700"
                                        : "bg-emerald-50 text-emerald-800"
                                }
                            >
                                {b.is_expired ? "Kedaluwarsa" : b.is_active ? "Aktif" : "Nonaktif"}
                            </Badge>
                            <span className="text-xs text-text-muted tabular-nums">
                                {b.used_count ?? 0}/{b.total_count ?? 0} dipakai
                            </span>
                        </button>
                    ))}
                </div>
            )}
            {creating && <VoucherForm onClose={() => setCreating(false)} />}
            {openId !== null && <VoucherPanel id={openId} onClose={() => setOpenId(null)} />}
        </section>
    );
}

function VoucherFields({
    form,
    withCodes,
}: {
    form: ReturnType<typeof useForm<{ name: string; amount: string; min_purchase: string; expires_on: string; is_active: boolean; codes: string; partner: string }>>;
    withCodes: boolean;
}) {
    const err = form.errors as Record<string, string | undefined>;
    return (
        <div className="space-y-3">
            <div>
                <label className={label}>Nama batch</label>
                <input className={input} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} maxLength={120} required />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <div>
                    <label className={label}>Nominal potongan, rupiah</label>
                    <input type="number" min={1} className={input} value={form.data.amount} onChange={(e) => form.setData("amount", e.target.value)} required />
                </div>
                <div>
                    <label className={label}>Minimal belanja, rupiah</label>
                    <input type="number" min={0} className={input} value={form.data.min_purchase} onChange={(e) => form.setData("min_purchase", e.target.value)} />
                </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <div>
                    <label className={label}>Berlaku sampai</label>
                    <input type="date" className={input} value={form.data.expires_on} onChange={(e) => form.setData("expires_on", e.target.value)} />
                </div>
                <label className="mt-6 flex items-center gap-2 text-[13px]">
                    <input type="checkbox" checked={form.data.is_active} onChange={(e) => form.setData("is_active", e.target.checked)} />
                    Aktif, bisa dipakai pelanggan
                </label>
            </div>
            {withCodes && (
                <>
                    <div>
                        <label className={label}>Kode voucher, satu per baris</label>
                        <textarea className={textarea} rows={5} value={form.data.codes} onChange={(e) => form.setData("codes", e.target.value)} placeholder={"JUNSO50A\nJUNSO50B"} />
                    </div>
                    <div>
                        <label className={label}>Partner, opsional</label>
                        <input className={input} value={form.data.partner} onChange={(e) => form.setData("partner", e.target.value)} maxLength={120} />
                    </div>
                </>
            )}
            {Object.values(err).filter(Boolean).length > 0 && (
                <p className="text-xs text-rose-700">{Object.values(err).filter(Boolean)[0]}</p>
            )}
        </div>
    );
}

function VoucherForm({ onClose }: { onClose: () => void }) {
    const form = useForm({ name: "", amount: "", min_purchase: "", expires_on: "", is_active: true, codes: "", partner: "" });
    return (
        <SidePanel title="Buat batch voucher" onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(`${BASE}/vouchers`, {
                        preserveScroll: true,
                        onSuccess: () => {
                            onClose();
                            router.reload({ only: ["data"] });
                        },
                    });
                }}
                className="space-y-4"
            >
                <VoucherFields form={form} withCodes />
                <button type="submit" className={btn.primary} disabled={form.processing}>
                    Simpan ke junso.id
                </button>
            </form>
        </SidePanel>
    );
}

function VoucherPanel({ id, onClose }: { id: number; onClose: () => void }) {
    const [q, setQ] = useState("");
    const [status, setStatus] = useState("");
    const [page, setPage] = useState(1);
    const url = `${BASE}/detail/voucher/${id}?${new URLSearchParams({ q, status, page: String(page) }).toString()}`;
    const { data, error, loading, reload } = useDetail<VoucherDetail>(url);
    const b = data?.batch;
    const form = useForm({ name: "", amount: "", min_purchase: "", expires_on: "", is_active: true, codes: "", partner: "" });
    const importForm = useForm({ codes: "", partner: "", name: "" });
    const [filled, setFilled] = useState(false);
    useEffect(() => {
        if (b && !filled) {
            form.setData({
                name: b.name,
                amount: String(b.amount),
                min_purchase: String(b.min_purchase ?? 0),
                expires_on: b.expires_on ?? "",
                is_active: b.is_active,
                codes: "",
                partner: "",
            });
            setFilled(true);
        }
    }, [b, filled, form]);
    const after = () => {
        reload();
        router.reload({ only: ["data"] });
    };

    return (
        <SidePanel title={b?.name ?? "Voucher"} description={b ? `${b.used_count ?? 0} dari ${b.total_count ?? 0} kode dipakai` : undefined} onClose={onClose} width="36rem">
            <div className="space-y-5">
                <PanelState loading={loading && !b} error={error} />
                {b && (
                    <>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.post(`${BASE}/vouchers/${id}`, { preserveScroll: true, preserveState: true, onSuccess: after });
                            }}
                            className="space-y-3"
                        >
                            <VoucherFields form={form} withCodes={false} />
                            <div className="flex flex-wrap gap-2">
                                <button type="submit" className={btn.primary} disabled={form.processing}>
                                    Simpan perubahan
                                </button>
                                <a href={`${BASE}/vouchers/${id}/export`} className={btn.secondary}>
                                    <Download /> Unduh CSV
                                </a>
                                <button
                                    type="button"
                                    className={btn.danger}
                                    onClick={() => {
                                        if (window.confirm(`Hapus batch ${b.name}? Batch yang kodenya sudah dipakai tidak bisa dihapus.`)) {
                                            postAction(`${BASE}/vouchers/${id}/delete`, { name: b.name }, () => {
                                                onClose();
                                                router.reload({ only: ["data"] });
                                            });
                                        }
                                    }}
                                >
                                    <Trash2 /> Hapus batch
                                </button>
                            </div>
                        </form>

                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                importForm.transform((d) => ({ ...d, name: b.name }));
                                importForm.post(`${BASE}/vouchers/${id}/codes`, {
                                    preserveScroll: true,
                                    preserveState: true,
                                    onSuccess: () => {
                                        importForm.reset();
                                        after();
                                    },
                                });
                            }}
                            className="space-y-2 rounded-xl border border-border-subtle p-3"
                        >
                            <p className="text-xs font-semibold text-text-primary">Tambah kode</p>
                            <textarea className={textarea} rows={3} value={importForm.data.codes} onChange={(e) => importForm.setData("codes", e.target.value)} placeholder="Satu kode per baris. Kode yang sudah ada dilewati." />
                            <input className={input} value={importForm.data.partner} onChange={(e) => importForm.setData("partner", e.target.value)} placeholder="Partner, opsional" />
                            {importForm.errors.codes && <p className="text-xs text-rose-700">{importForm.errors.codes}</p>}
                            <button type="submit" className={btn.secondary} disabled={importForm.processing}>
                                Tambah kode
                            </button>
                        </form>

                        <div>
                            <div className="mb-2 flex flex-wrap gap-2">
                                <input className={`${input} sm:w-48`} value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} placeholder="Cari kode" />
                                <select className={`${input} sm:w-40`} value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}>
                                    <option value="">Semua kode</option>
                                    <option value="available">Tersedia</option>
                                    <option value="used">Sudah dipakai</option>
                                </select>
                            </div>
                            <div className="divide-y divide-border-subtle">
                                {data.data.map((c) => (
                                    <div key={c.id} className="flex items-center gap-2 py-1.5 text-[13px]">
                                        <span className="min-w-0 flex-1 font-mono">{c.code}</span>
                                        {c.partner && <span className="text-xs text-text-muted">{c.partner}</span>}
                                        {c.order_number ? (
                                            <Badge tone="bg-emerald-50 text-emerald-800">#{c.order_number}</Badge>
                                        ) : (
                                            <button
                                                type="button"
                                                className="rounded-md p-1 text-text-muted hover:bg-rose-50 hover:text-rose-700"
                                                aria-label={`Hapus kode ${c.code}`}
                                                onClick={() => {
                                                    if (!window.confirm(`Hapus kode voucher ${c.code}? Tindakan ini tidak bisa dibatalkan.`)) return;
                                                    postAction(`${BASE}/vouchers/${id}/codes/${c.id}/delete`, { code: c.code }, after);
                                                }}
                                            >
                                                <Trash2 className="h-3.5 w-3.5" />
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </div>
                            <Pager meta={data.meta} onPage={setPage} />
                        </div>
                    </>
                )}
            </div>
        </SidePanel>
    );
}

// ------------------------------------------------------------------ Produk

type Category = { id: number; name: string };
type ProductRow = {
    id: number;
    name: string;
    slug: string;
    category: string | null;
    price: number | null;
    sku: string | null;
    stock: number;
    variants_count: number;
    is_active: boolean;
    image_url: string | null;
    url: string;
};
type ProductVariant = {
    id: number;
    name: string | null;
    sku: string;
    barcode: string | null;
    price: number;
    weight_grams: number;
    length_cm: number | string | null;
    width_cm: number | string | null;
    height_cm: number | string | null;
    stock: number;
    is_default: boolean;
    is_active: boolean;
};
type ProductDetail = {
    product: {
        id: number;
        name: string;
        slug: string;
        url: string;
        category_id: number | null;
        tagline: string | null;
        short_description: string | null;
        description: string | null;
        how_to_use: string | null;
        is_active: boolean;
        variants: ProductVariant[];
        images: Array<{ id: number; url: string; alt: string | null }>;
    };
    categories: Category[];
};
type VariantForm = {
    id: string;
    name: string;
    sku: string;
    barcode: string;
    price: string;
    stock: string;
    weight_grams: string;
    length_cm: string;
    width_cm: string;
    height_cm: string;
    is_active: boolean;
};

const MAX_PRODUCT_IMAGES = 8;

function emptyVariant(): VariantForm {
    return { id: "", name: "", sku: "", barcode: "", price: "", stock: "", weight_grams: "", length_cm: "", width_cm: "", height_cm: "", is_active: true };
}

function ProductsTab({
    data,
    filters,
}: {
    data: { data: ProductRow[]; meta: Meta; categories: Category[] };
    filters: PageProps["filters"];
}) {
    const [editing, setEditing] = useState<number | "new" | null>(null);
    return (
        <section className={card}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <SearchBox value={filters.q} placeholder="Cari nama atau SKU" onSubmit={(q) => go({ tab: "produk", q })} />
                <button type="button" className={btn.primary} onClick={() => setEditing("new")}>
                    <Plus /> Tambah produk
                </button>
            </div>
            <p className="mb-3 rounded-lg bg-surface-muted px-3 py-2 text-xs text-text-muted">
                Di sini untuk isi produk website: nama, deskripsi, cara pakai, foto, kategori, dan varian. Harga dan stok produk yang sudah ada tetap diubah dari menu Stok dan Harga CRM.
            </p>
            {data.data.length === 0 ? (
                <Empty text="Produk tidak ditemukan." />
            ) : (
                <div className="divide-y divide-border-subtle">
                    {data.data.map((p) => (
                        <button
                            key={p.id}
                            type="button"
                            onClick={() => setEditing(p.id)}
                            className="flex w-full items-center gap-3 py-2.5 text-left hover:bg-surface-muted/50"
                        >
                            <span className="flex h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-border-subtle bg-surface-muted">
                                {p.image_url ? <img src={p.image_url} alt="" className="h-full w-full object-cover" /> : <ImageIcon className="h-4 w-4 text-text-muted" />}
                            </span>
                            <span className="min-w-0 flex-1">
                                <span className="block truncate text-[13px] font-semibold text-text-primary">
                                    {p.name} {!p.is_active && <Badge>Disembunyikan</Badge>}
                                </span>
                                <span className="block truncate text-xs text-text-muted">
                                    {[p.sku, p.category, p.variants_count > 1 ? `${p.variants_count} varian` : null].filter(Boolean).join(" · ")}
                                </span>
                            </span>
                            <span className="shrink-0 text-right">
                                <span className="block text-[13px] font-semibold tabular-nums">{p.price !== null ? formatRupiah(p.price) : "-"}</span>
                                <span className={`block text-xs tabular-nums ${p.stock <= 0 ? "text-rose-700" : "text-text-muted"}`}>Stok {p.stock}</span>
                            </span>
                        </button>
                    ))}
                </div>
            )}
            <Pager meta={data.meta} onPage={(page) => go({ tab: "produk", q: filters.q, page })} />
            {editing === "new" && <ProductForm detail={null} categories={data.categories} onClose={() => setEditing(null)} />}
            {typeof editing === "number" && <ProductEditor id={editing} onClose={() => setEditing(null)} />}
        </section>
    );
}

function ProductEditor({ id, onClose }: { id: number; onClose: () => void }) {
    const { data, error, loading } = useDetail<ProductDetail>(`${BASE}/detail/produk/${id}`);
    if (!data) {
        return (
            <SidePanel title="Ubah produk" onClose={onClose}>
                <PanelState loading={loading} error={error} />
            </SidePanel>
        );
    }
    return <ProductForm detail={data.product} categories={data.categories} onClose={onClose} />;
}

function ProductForm({
    detail,
    categories,
    onClose,
}: {
    detail: ProductDetail["product"] | null;
    categories: Category[];
    onClose: () => void;
}) {
    const str = (v: number | string | null | undefined) => (v === null || v === undefined ? "" : String(v));
    const initialVariants: VariantForm[] = detail
        ? detail.variants.map((v) => ({
              id: String(v.id),
              name: v.name ?? "",
              sku: v.sku,
              barcode: v.barcode ?? "",
              price: String(v.price),
              stock: String(v.stock),
              weight_grams: String(v.weight_grams),
              length_cm: str(v.length_cm),
              width_cm: str(v.width_cm),
              height_cm: str(v.height_cm),
              is_active: v.is_active,
          }))
        : [emptyVariant()];
    const form = useForm({
        name: detail?.name ?? "",
        slug: detail?.slug ?? "",
        category_id: detail?.category_id ? String(detail.category_id) : "",
        tagline: detail?.tagline ?? "",
        short_description: detail?.short_description ?? "",
        description: detail?.description ?? "",
        how_to_use: detail?.how_to_use ?? "",
        is_active: detail?.is_active ?? true,
        default_variant_index: Math.max(0, detail ? detail.variants.findIndex((v) => v.is_default) : 0),
        variants: initialVariants,
        images: [] as File[],
        remove_image_ids: [] as number[],
    });
    const [previews, setPreviews] = useState<string[]>([]);
    useEffect(() => {
        const urls = form.data.images.map((f) => URL.createObjectURL(f));
        setPreviews(urls);
        return () => urls.forEach((u) => URL.revokeObjectURL(u));
    }, [form.data.images]);

    const err = Object.values(form.errors).filter(Boolean)[0];
    const done = () => {
        onClose();
        router.reload({ only: ["data"] });
    };
    const setVariant = (i: number, patch: Partial<VariantForm>) =>
        form.setData(
            "variants",
            form.data.variants.map((v, idx) => (idx === i ? { ...v, ...patch } : v)),
        );
    const removeVariant = (i: number) => {
        const next = form.data.variants.filter((_, idx) => idx !== i);
        const d = form.data.default_variant_index;
        form.setData((prev) => ({
            ...prev,
            variants: next,
            default_variant_index: d === i ? 0 : d > i ? d - 1 : d,
        }));
    };
    const toggleRemoveImage = (imageId: number) =>
        form.setData(
            "remove_image_ids",
            form.data.remove_image_ids.includes(imageId)
                ? form.data.remove_image_ids.filter((x) => x !== imageId)
                : [...form.data.remove_image_ids, imageId],
        );

    return (
        <SidePanel title={detail ? "Ubah produk website" : "Tambah produk website"} onClose={onClose}>
            <form
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    form.post(detail ? `${BASE}/products/${detail.id}` : `${BASE}/products`, {
                        forceFormData: true,
                        preserveScroll: true,
                        onSuccess: done,
                    });
                }}
                className="space-y-4"
            >
                {detail && (
                    <a href={detail.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-xs font-semibold text-navy hover:underline">
                        <ExternalLink className="h-3.5 w-3.5" /> Lihat di junso.id
                    </a>
                )}
                <div className="space-y-3">
                    <div>
                        <label className={label}>Nama produk</label>
                        <input className={input} value={form.data.name} onChange={(e) => form.setData("name", e.target.value)} maxLength={255} required />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div>
                            <label className={label}>Kategori</label>
                            <select className={input} value={form.data.category_id} onChange={(e) => form.setData("category_id", e.target.value)}>
                                <option value="">Tanpa kategori</option>
                                {categories.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className={label}>Alamat halaman, opsional</label>
                            <input className={input} value={form.data.slug} onChange={(e) => form.setData("slug", e.target.value)} maxLength={255} placeholder="Otomatis dari nama" />
                        </div>
                    </div>
                    <div>
                        <label className={label}>Tagline</label>
                        <input className={input} value={form.data.tagline} onChange={(e) => form.setData("tagline", e.target.value)} maxLength={255} />
                    </div>
                    <div>
                        <label className={label}>Deskripsi singkat</label>
                        <textarea className={textarea} rows={2} value={form.data.short_description} onChange={(e) => form.setData("short_description", e.target.value)} maxLength={1000} />
                    </div>
                    <div>
                        <label className={label}>Deskripsi</label>
                        <textarea className={textarea} rows={5} value={form.data.description} onChange={(e) => form.setData("description", e.target.value)} maxLength={5000} />
                    </div>
                    <div>
                        <label className={label}>Cara pakai</label>
                        <textarea className={textarea} rows={3} value={form.data.how_to_use} onChange={(e) => form.setData("how_to_use", e.target.value)} maxLength={2000} />
                    </div>
                    <label className="flex items-center gap-2 text-[13px]">
                        <input type="checkbox" checked={form.data.is_active} onChange={(e) => form.setData("is_active", e.target.checked)} />
                        Tampil di website
                    </label>
                </div>

                <div>
                    <p className={label}>Foto produk</p>
                    <div className="flex flex-wrap gap-2">
                        {(detail?.images ?? []).map((img) => {
                            const removed = form.data.remove_image_ids.includes(img.id);
                            return (
                                <button
                                    key={img.id}
                                    type="button"
                                    onClick={() => toggleRemoveImage(img.id)}
                                    title={removed ? "Batal hapus" : "Hapus foto ini"}
                                    className={`relative h-20 w-20 overflow-hidden rounded-lg border ${removed ? "border-rose-300 opacity-40" : "border-border-subtle"}`}
                                >
                                    <img src={img.url} alt={img.alt ?? ""} className="h-full w-full object-cover" />
                                    <span className="absolute top-1 right-1 rounded bg-white/90 p-0.5">
                                        <Trash2 className="h-3 w-3 text-rose-700" />
                                    </span>
                                </button>
                            );
                        })}
                        {previews.map((u, i) => (
                            <button
                                key={u}
                                type="button"
                                title="Batal tambah foto ini"
                                onClick={() => form.setData("images", form.data.images.filter((_, idx) => idx !== i))}
                                className="relative h-20 w-20 overflow-hidden rounded-lg border border-emerald-300"
                            >
                                <img src={u} alt="" className="h-full w-full object-cover" />
                                <span className="absolute bottom-0 left-0 right-0 bg-emerald-600/90 text-center text-[10px] font-semibold text-white">Baru</span>
                            </button>
                        ))}
                    </div>
                    {form.data.images.length < MAX_PRODUCT_IMAGES && (
                        <input
                            type="file"
                            multiple
                            accept="image/png,image/jpeg,image/webp"
                            className="mt-2 block w-full max-w-full text-[13.5px]"
                            onChange={(e) => {
                                const picked = Array.from(e.target.files ?? []);
                                form.setData("images", [...form.data.images, ...picked].slice(0, MAX_PRODUCT_IMAGES));
                                e.target.value = "";
                            }}
                        />
                    )}
                    <p className="mt-1 text-[11px] text-text-muted">Klik foto lama untuk menandai hapus. Maksimal {MAX_PRODUCT_IMAGES} foto baru sekali simpan, tiap foto paling besar 5 MB.</p>
                </div>

                <div className="space-y-2">
                    <div className="flex items-center justify-between">
                        <p className={label}>Varian</p>
                        <button type="button" className={btn.secondary} onClick={() => form.setData("variants", [...form.data.variants, emptyVariant()])}>
                            <Plus /> Tambah varian
                        </button>
                    </div>
                    {form.data.variants.map((v, i) => {
                        const isNew = v.id === "";
                        return (
                            <div key={i} className="space-y-2 rounded-xl border border-border-subtle p-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <label className="flex items-center gap-2 text-xs font-semibold">
                                        <input type="radio" name="default_variant" checked={form.data.default_variant_index === i} onChange={() => form.setData("default_variant_index", i)} />
                                        Varian utama
                                    </label>
                                    <div className="flex items-center gap-3">
                                        <label className="flex items-center gap-1.5 text-xs">
                                            <input type="checkbox" checked={v.is_active} onChange={(e) => setVariant(i, { is_active: e.target.checked })} />
                                            Aktif
                                        </label>
                                        {form.data.variants.length > 1 && (
                                            <button type="button" className="text-xs font-semibold text-rose-700 hover:underline" onClick={() => removeVariant(i)}>
                                                Hapus varian
                                            </button>
                                        )}
                                    </div>
                                </div>
                                <div className="grid gap-2 sm:grid-cols-3">
                                    <div>
                                        <label className={label}>Nama varian</label>
                                        <input className={input} value={v.name} onChange={(e) => setVariant(i, { name: e.target.value })} maxLength={255} placeholder="Contoh: 30 ml" />
                                    </div>
                                    <div>
                                        <label className={label}>SKU</label>
                                        <input className={input} value={v.sku} onChange={(e) => setVariant(i, { sku: e.target.value })} maxLength={100} required />
                                    </div>
                                    <div>
                                        <label className={label}>Barcode</label>
                                        <input className={input} value={v.barcode} onChange={(e) => setVariant(i, { barcode: e.target.value })} maxLength={50} />
                                    </div>
                                </div>
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                    <div>
                                        <label className={label}>Berat, gram</label>
                                        <input type="number" min={1} className={input} value={v.weight_grams} onChange={(e) => setVariant(i, { weight_grams: e.target.value })} required />
                                    </div>
                                    <div>
                                        <label className={label}>Panjang, cm</label>
                                        <input type="number" min={0} step="0.1" className={input} value={v.length_cm} onChange={(e) => setVariant(i, { length_cm: e.target.value })} />
                                    </div>
                                    <div>
                                        <label className={label}>Lebar, cm</label>
                                        <input type="number" min={0} step="0.1" className={input} value={v.width_cm} onChange={(e) => setVariant(i, { width_cm: e.target.value })} />
                                    </div>
                                    <div>
                                        <label className={label}>Tinggi, cm</label>
                                        <input type="number" min={0} step="0.1" className={input} value={v.height_cm} onChange={(e) => setVariant(i, { height_cm: e.target.value })} />
                                    </div>
                                </div>
                                {isNew ? (
                                    <div className="grid grid-cols-2 gap-2">
                                        <div>
                                            <label className={label}>Harga</label>
                                            <input type="number" min={0} className={input} value={v.price} onChange={(e) => setVariant(i, { price: e.target.value })} required />
                                        </div>
                                        <div>
                                            <label className={label}>Stok awal di website</label>
                                            <input type="number" min={0} className={input} value={v.stock} onChange={(e) => setVariant(i, { stock: e.target.value })} required />
                                        </div>
                                    </div>
                                ) : (
                                    <p className="text-xs text-text-muted">
                                        Harga {formatRupiah(Number(v.price))} · Stok {v.stock}. Ubah lewat menu Stok dan Harga CRM.
                                    </p>
                                )}
                            </div>
                        );
                    })}
                </div>

                {err && <p className="text-xs text-rose-700">{err}</p>}
                <div className="flex flex-wrap gap-2">
                    <button type="submit" className={btn.primary} disabled={form.processing}>
                        {form.processing ? "Menyimpan..." : "Simpan ke junso.id"}
                    </button>
                    {detail && (
                        <button
                            type="button"
                            className={btn.danger}
                            onClick={() => {
                                if (window.confirm(`Hapus produk ${detail.name} dari junso.id? Foto dan variannya ikut terhapus di website. Data SKU di CRM tidak ikut terhapus.`)) {
                                    postAction(`${BASE}/products/${detail.id}/delete`, { name: detail.name }, done);
                                }
                            }}
                        >
                            <Trash2 /> Hapus produk
                        </button>
                    )}
                </div>
            </form>
        </SidePanel>
    );
}

// --------------------------------------------------------------- Testimoni

function ImagePicker({
    title,
    currentUrl,
    file,
    removed,
    onFile,
    onRemove,
    accept = "image/png,image/jpeg,image/webp",
}: {
    title: string;
    currentUrl: string | null;
    file: File | null;
    removed: boolean;
    onFile: (f: File | null) => void;
    onRemove: (r: boolean) => void;
    accept?: string;
}) {
    const [preview, setPreview] = useState<string | null>(null);
    useEffect(() => {
        if (!file) {
            setPreview(null);
            return;
        }
        const u = URL.createObjectURL(file);
        setPreview(u);
        return () => URL.revokeObjectURL(u);
    }, [file]);
    const shown = preview ?? (removed ? null : currentUrl);
    return (
        <div>
            <p className={label}>{title}</p>
            <div className="flex items-center gap-3">
                <div className="flex h-20 w-20 shrink-0 items-center justify-center overflow-hidden rounded-lg border border-border-subtle bg-surface-muted">
                    {shown ? <img src={shown} alt={title} className="h-full w-full object-cover" /> : <ImageIcon className="h-5 w-5 text-text-muted" />}
                </div>
                <div className="min-w-0 flex-1 space-y-1">
                    <input
                        type="file"
                        accept={accept}
                        onChange={(e) => {
                            onFile(e.target.files?.[0] ?? null);
                            onRemove(false);
                        }}
                        className="w-full max-w-full text-[14px] sm:text-[13px]"
                    />
                    {(currentUrl || file) && (
                        <label className="flex items-center gap-1.5 text-xs text-text-muted">
                            <input
                                type="checkbox"
                                checked={removed}
                                onChange={(e) => {
                                    onRemove(e.target.checked);
                                    if (e.target.checked) onFile(null);
                                }}
                            />
                            Hapus gambar
                        </label>
                    )}
                </div>
            </div>
        </div>
    );
}

function TestimonialsTab({ data }: { data: { data: Testimonial[] } }) {
    const [editing, setEditing] = useState<Testimonial | "new" | null>(null);
    return (
        <section className={card}>
            <div className="mb-3 flex justify-end">
                <button type="button" className={btn.primary} onClick={() => setEditing("new")}>
                    <Plus /> Tambah testimoni
                </button>
            </div>
            {data.data.length === 0 ? (
                <Empty text="Belum ada testimoni." />
            ) : (
                <div className="grid gap-3 sm:grid-cols-2">
                    {data.data.map((t) => (
                        <button key={t.id} type="button" onClick={() => setEditing(t)} className="rounded-xl border border-border-subtle p-3 text-left hover:border-navy/30">
                            <div className="mb-2 flex gap-2">
                                {[t.before_url, t.after_url].map((u, i) => (
                                    <div key={i} className="h-14 w-14 overflow-hidden rounded-lg bg-surface-muted">
                                        {u && <img src={u} alt="" className="h-full w-full object-cover" />}
                                    </div>
                                ))}
                            </div>
                            <p className="text-[13px] font-semibold text-text-primary">
                                {t.author} {!t.is_active && <Badge>Disembunyikan</Badge>}
                            </p>
                            <p className="line-clamp-2 text-xs text-text-muted">{t.quote}</p>
                        </button>
                    ))}
                </div>
            )}
            {editing !== null && <TestimonialForm item={editing === "new" ? null : editing} onClose={() => setEditing(null)} />}
        </section>
    );
}

function TestimonialForm({ item, onClose }: { item: Testimonial | null; onClose: () => void }) {
    const form = useForm({
        author: item?.author ?? "",
        product_caption: item?.product_caption ?? "",
        quote: item?.quote ?? "",
        sort_order: String(item?.sort_order ?? 0),
        is_active: item?.is_active ?? true,
        before: null as File | null,
        after: null as File | null,
        before_path: item?.before_path ?? "",
        after_path: item?.after_path ?? "",
        remove_before: false,
        remove_after: false,
    });
    const err = Object.values(form.errors).filter(Boolean)[0];
    const done = () => {
        onClose();
        router.reload({ only: ["data"] });
    };
    return (
        <SidePanel title={item ? "Ubah testimoni" : "Tambah testimoni"} onClose={onClose}>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post(item ? `${BASE}/testimonials/${item.id}` : `${BASE}/testimonials`, {
                        forceFormData: true,
                        preserveScroll: true,
                        onSuccess: done,
                    });
                }}
                className="space-y-3"
            >
                <div>
                    <label className={label}>Nama</label>
                    <input className={input} value={form.data.author} onChange={(e) => form.setData("author", e.target.value)} maxLength={120} required />
                </div>
                <div>
                    <label className={label}>Keterangan produk, opsional</label>
                    <input className={input} value={form.data.product_caption} onChange={(e) => form.setData("product_caption", e.target.value)} maxLength={200} />
                </div>
                <div>
                    <label className={label}>Kutipan</label>
                    <textarea className={textarea} rows={4} value={form.data.quote} onChange={(e) => form.setData("quote", e.target.value)} maxLength={1000} required />
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <ImagePicker title="Foto sebelum" currentUrl={item?.before_url ?? null} file={form.data.before} removed={form.data.remove_before} onFile={(f) => form.setData("before", f)} onRemove={(r) => form.setData("remove_before", r)} />
                    <ImagePicker title="Foto sesudah" currentUrl={item?.after_url ?? null} file={form.data.after} removed={form.data.remove_after} onFile={(f) => form.setData("after", f)} onRemove={(r) => form.setData("remove_after", r)} />
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label className={label}>Urutan tampil</label>
                        <input type="number" min={0} className={input} value={form.data.sort_order} onChange={(e) => form.setData("sort_order", e.target.value)} />
                    </div>
                    <label className="mt-6 flex items-center gap-2 text-[13px]">
                        <input type="checkbox" checked={form.data.is_active} onChange={(e) => form.setData("is_active", e.target.checked)} />
                        Tampil di website
                    </label>
                </div>
                {err && <p className="text-xs text-rose-700">{err}</p>}
                <div className="flex flex-wrap gap-2">
                    <button type="submit" className={btn.primary} disabled={form.processing}>
                        {form.processing ? "Mengunggah..." : "Simpan ke junso.id"}
                    </button>
                    {item && (
                        <button
                            type="button"
                            className={btn.danger}
                            onClick={() => {
                                if (window.confirm(`Hapus testimoni ${item.author}?`)) {
                                    postAction(`${BASE}/testimonials/${item.id}/delete`, { name: item.author }, done);
                                }
                            }}
                        >
                            <Trash2 /> Hapus
                        </button>
                    )}
                </div>
            </form>
        </SidePanel>
    );
}

// ---------------------------------------------------------------- Halaman

type PageDetail = {
    page: {
        id: number;
        title: string;
        slug: string;
        url: string;
        meta_title: string | null;
        meta_description: string | null;
        is_active: boolean;
        banner_path: string | null;
        banner_url: string | null;
        blocks: Array<PageBlock & { url?: string | null }>;
    };
};

function PagesTab({ data }: { data: { data: PageRow[] } }) {
    const [editing, setEditing] = useState<number | "new" | null>(null);
    return (
        <section className={card}>
            <div className="mb-3 flex justify-end">
                <button type="button" className={btn.primary} onClick={() => setEditing("new")}>
                    <Plus /> Buat halaman
                </button>
            </div>
            {data.data.length === 0 ? (
                <Empty text="Belum ada halaman statis." />
            ) : (
                <div className="divide-y divide-border-subtle">
                    {data.data.map((p) => (
                        <div key={p.id} className="flex flex-wrap items-center gap-3 py-2.5">
                            <button type="button" onClick={() => setEditing(p.id)} className="min-w-0 flex-1 text-left">
                                <span className="block text-[13px] font-semibold text-text-primary">{p.title}</span>
                                <span className="block text-xs text-text-muted">/{p.slug} · diubah {formatDateTime(p.updated_at)}</span>
                            </button>
                            <Badge tone={p.is_active ? "bg-emerald-50 text-emerald-800" : undefined}>{p.is_active ? "Tayang" : "Draf"}</Badge>
                            <a href={p.url} target="_blank" rel="noreferrer" className={btn.ghost} aria-label={`Lihat ${p.title}`}>
                                <ExternalLink />
                            </a>
                        </div>
                    ))}
                </div>
            )}
            {editing === "new" && <PageForm detail={null} onClose={() => setEditing(null)} />}
            {typeof editing === "number" && <PageEditor id={editing} onClose={() => setEditing(null)} />}
        </section>
    );
}

function PageEditor({ id, onClose }: { id: number; onClose: () => void }) {
    const { data, error, loading } = useDetail<PageDetail>(`${BASE}/detail/halaman/${id}`);
    if (!data) {
        return (
            <SidePanel title="Ubah halaman" onClose={onClose}>
                <PanelState loading={loading} error={error} />
            </SidePanel>
        );
    }
    return <PageForm detail={data.page} onClose={onClose} />;
}

function PageForm({ detail, onClose }: { detail: PageDetail["page"] | null; onClose: () => void }) {
    const form = useForm({
        title: detail?.title ?? "",
        slug: detail?.slug ?? "",
        meta_title: detail?.meta_title ?? "",
        meta_description: detail?.meta_description ?? "",
        is_active: detail?.is_active ?? false,
        banner: null as File | null,
        banner_path: detail?.banner_path ?? "",
        remove_banner: false,
        blocks: (detail?.blocks ?? []).map((b) => ({
            type: b.type,
            text: b.text ?? "",
            level: b.level ?? 2,
            alt: b.alt ?? "",
            label: b.label ?? "",
            url: b.type === "button" ? (b.url ?? "") : "",
            path: b.path ?? "",
            file: null as File | null,
            preview: b.type === "image" ? (b.url ?? null) : null,
        })),
    });
    const blocks = form.data.blocks;
    const setBlocks = (next: typeof blocks) => form.setData("blocks", next);
    const update = (i: number, patch: Partial<(typeof blocks)[number]>) => setBlocks(blocks.map((b, j) => (j === i ? { ...b, ...patch } : b)));
    const move = (i: number, d: -1 | 1) => {
        const j = i + d;
        if (j < 0 || j >= blocks.length) return;
        const next = [...blocks];
        [next[i], next[j]] = [next[j], next[i]];
        setBlocks(next);
    };
    const add = (type: PageBlock["type"]) =>
        setBlocks([...blocks, { type, text: "", level: 2, alt: "", label: "", url: "", path: "", file: null, preview: null }]);
    const err = Object.values(form.errors).filter(Boolean)[0];
    const done = () => {
        onClose();
        router.reload({ only: ["data"] });
    };
    const slugify = (s: string) => s.toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "");

    return (
        <SidePanel title={detail ? "Ubah halaman" : "Buat halaman"} description={detail ? detail.url : undefined} onClose={onClose} width="40rem">
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({
                        ...d,
                        blocks: d.blocks.map(({ preview: _p, ...b }) => {
                            void _p;
                            return b;
                        }),
                    }));
                    form.post(detail ? `${BASE}/pages/${detail.id}` : `${BASE}/pages`, {
                        forceFormData: true,
                        preserveScroll: true,
                        onSuccess: done,
                    });
                }}
                className="space-y-3"
            >
                <div className="grid gap-3 sm:grid-cols-2">
                    <div>
                        <label className={label}>Judul</label>
                        <input
                            className={input}
                            value={form.data.title}
                            onChange={(e) => {
                                form.setData("title", e.target.value);
                                if (!detail && (form.data.slug === "" || form.data.slug === slugify(form.data.title))) {
                                    form.setData("slug", slugify(e.target.value));
                                }
                            }}
                            maxLength={150}
                            required
                        />
                    </div>
                    <div>
                        <label className={label}>Alamat halaman</label>
                        <input className={input} value={form.data.slug} onChange={(e) => form.setData("slug", e.target.value)} placeholder="tentang-kami" maxLength={150} required />
                    </div>
                </div>
                <div>
                    <label className={label}>Judul untuk Google, opsional</label>
                    <input className={input} value={form.data.meta_title} onChange={(e) => form.setData("meta_title", e.target.value)} maxLength={255} />
                </div>
                <div>
                    <label className={label}>Deskripsi untuk Google, opsional</label>
                    <textarea className={textarea} rows={2} value={form.data.meta_description} onChange={(e) => form.setData("meta_description", e.target.value)} maxLength={500} />
                </div>
                <ImagePicker title="Banner, rasio 16:6" currentUrl={detail?.banner_url ?? null} file={form.data.banner} removed={form.data.remove_banner} onFile={(f) => form.setData("banner", f)} onRemove={(r) => form.setData("remove_banner", r)} />

                <div className="space-y-2">
                    <p className={label}>Isi halaman</p>
                    {blocks.length === 0 && <p className="text-xs text-text-muted">Belum ada isi. Tambahkan blok di bawah.</p>}
                    {blocks.map((b, i) => (
                        <div key={i} className="space-y-2 rounded-xl border border-border-subtle p-3">
                            <div className="flex items-center gap-1">
                                <span className="flex-1 text-xs font-semibold text-text-muted">
                                    {{ heading: "Judul", paragraph: "Paragraf", image: "Gambar", button: "Tombol" }[b.type]}
                                </span>
                                <button type="button" className="rounded p-1 hover:bg-surface-muted" onClick={() => move(i, -1)} aria-label="Naikkan"><ArrowUp className="h-3.5 w-3.5" /></button>
                                <button type="button" className="rounded p-1 hover:bg-surface-muted" onClick={() => move(i, 1)} aria-label="Turunkan"><ArrowDown className="h-3.5 w-3.5" /></button>
                                <button type="button" className="rounded p-1 text-rose-700 hover:bg-rose-50" onClick={() => setBlocks(blocks.filter((_, j) => j !== i))} aria-label="Hapus blok"><Trash2 className="h-3.5 w-3.5" /></button>
                            </div>
                            {b.type === "heading" && (
                                <div className="flex gap-2">
                                    <select className={`${input} w-28`} value={b.level} onChange={(e) => update(i, { level: Number(e.target.value) })}>
                                        <option value={2}>Besar</option>
                                        <option value={3}>Sedang</option>
                                    </select>
                                    <input className={input} value={b.text} onChange={(e) => update(i, { text: e.target.value })} placeholder="Teks judul" />
                                </div>
                            )}
                            {b.type === "paragraph" && (
                                <textarea className={textarea} rows={4} value={b.text} onChange={(e) => update(i, { text: e.target.value })} maxLength={5000} />
                            )}
                            {b.type === "image" && (
                                <div className="space-y-2">
                                    <ImagePicker
                                        title="Gambar"
                                        currentUrl={b.preview}
                                        file={b.file}
                                        removed={false}
                                        onFile={(f) => update(i, { file: f })}
                                        onRemove={() => update(i, { file: null, path: "", preview: null })}
                                    />
                                    <input className={input} value={b.alt} onChange={(e) => update(i, { alt: e.target.value })} placeholder="Keterangan gambar" />
                                </div>
                            )}
                            {b.type === "button" && (
                                <div className="grid gap-2 sm:grid-cols-2">
                                    <input className={input} value={b.label} onChange={(e) => update(i, { label: e.target.value })} placeholder="Teks tombol" />
                                    <input className={input} value={b.url} onChange={(e) => update(i, { url: e.target.value })} placeholder="/katalog atau https://..." />
                                </div>
                            )}
                        </div>
                    ))}
                    <div className="flex flex-wrap gap-2">
                        <button type="button" className={btn.secondary} onClick={() => add("heading")}><Plus /> Judul</button>
                        <button type="button" className={btn.secondary} onClick={() => add("paragraph")}><Plus /> Paragraf</button>
                        <button type="button" className={btn.secondary} onClick={() => add("image")}><Plus /> Gambar</button>
                        <button type="button" className={btn.secondary} onClick={() => add("button")}><Plus /> Tombol</button>
                    </div>
                </div>

                <label className="flex items-center gap-2 text-[13px]">
                    <input type="checkbox" checked={form.data.is_active} onChange={(e) => form.setData("is_active", e.target.checked)} />
                    Tayang di website
                </label>
                {err && <p className="text-xs text-rose-700">{err}</p>}
                <div className="flex flex-wrap gap-2">
                    <button type="submit" className={btn.primary} disabled={form.processing}>
                        {form.processing ? "Menyimpan..." : "Simpan ke junso.id"}
                    </button>
                    {detail && (
                        <button
                            type="button"
                            className={btn.danger}
                            onClick={() => {
                                if (window.confirm(`Hapus halaman ${detail.title}?`)) {
                                    postAction(`${BASE}/pages/${detail.id}/delete`, { name: detail.title }, done);
                                }
                            }}
                        >
                            <Trash2 /> Hapus halaman
                        </button>
                    )}
                </div>
            </form>
        </SidePanel>
    );
}

// -------------------------------------------------------------- Pengaturan

type FieldDef = { key: string; label: string; type: "text" | "number" | "bool" | "textarea" | "select"; options?: Option[]; hint?: string };

const SETTING_GROUPS: Array<{ title: string; fields: FieldDef[] }> = [
    {
        title: "Pesanan dan pembayaran",
        fields: [
            { key: "payment_deadline_hours", label: "Batas waktu bayar, jam", type: "number" },
            { key: "auto_complete_days", label: "Selesai otomatis setelah dikirim, hari", type: "number" },
            { key: "free_shipping_first_order_enabled", label: "Gratis ongkir pesanan pertama", type: "bool" },
            { key: "doku_mode", label: "Mode bayar otomatis DOKU", type: "select", options: [{ value: "sandbox", label: "Uji coba" }, { value: "production", label: "Sungguhan" }] },
        ],
    },
    {
        title: "Pengumuman di atas website",
        fields: [
            { key: "announcement_enabled", label: "Tampilkan pengumuman", type: "bool" },
            { key: "announcement_text", label: "Teks pengumuman, maks. 120 huruf", type: "text" },
        ],
    },
    {
        title: "Poin dan diskon member",
        fields: [
            { key: "points_rupiah_per_point", label: "Belanja berapa rupiah untuk 1 poin", type: "number" },
            { key: "member_discount_threshold", label: "Minimal belanja untuk diskon member, rupiah", type: "number" },
            { key: "member_discount_percent", label: "Diskon member, persen", type: "number" },
        ],
    },
    {
        title: "Skin Club",
        fields: [
            { key: "membership_fee", label: "Iuran, rupiah", type: "number" },
            { key: "membership_duration_months", label: "Masa berlaku, bulan", type: "number" },
            { key: "membership_benefit_text", label: "Teks keuntungan", type: "text" },
            { key: "membership_bank", label: "Bank tujuan iuran", type: "text" },
            { key: "membership_account_number", label: "Nomor rekening iuran", type: "text" },
            { key: "membership_account_holder", label: "Atas nama rekening iuran", type: "text" },
            { key: "membership_facewash_promo_enabled", label: "Promo facewash gratis", type: "bool" },
            { key: "membership_facewash_free_shipping_enabled", label: "Gratis ongkir promo facewash", type: "bool" },
            { key: "membership_facewash_weight_grams", label: "Berat facewash, gram", type: "number" },
        ],
    },
    {
        title: "Gudang pengirim",
        fields: [
            { key: "origin_address", label: "Alamat gudang", type: "textarea" },
            { key: "origin_postal_code", label: "Kode pos gudang", type: "text" },
            { key: "origin_latitude", label: "Latitude gudang", type: "text" },
            { key: "origin_longitude", label: "Longitude gudang", type: "text" },
            { key: "biteship_couriers", label: "Kurir aktif, pisahkan dengan koma", type: "text" },
            { key: "biteship_shipper_name", label: "Nama pengirim", type: "text" },
            { key: "biteship_shipper_phone", label: "Telepon pengirim", type: "text" },
        ],
    },
    {
        title: "Kontak dan email",
        fields: [
            { key: "whatsapp_number", label: "Nomor WhatsApp toko", type: "text" },
            { key: "admin_notification_email", label: "Email notifikasi pesanan baru", type: "text" },
            { key: "mail_from_address", label: "Email pengirim", type: "text" },
            { key: "mail_from_name", label: "Nama pengirim email", type: "text" },
        ],
    },
    {
        title: "Analitik",
        fields: [
            { key: "analytics_ga4_id", label: "ID Google Analytics 4", type: "text" },
            { key: "analytics_meta_pixel_id", label: "ID Meta Pixel", type: "text" },
        ],
    },
];

const SECRET_LABELS: Record<string, string> = {
    biteship_api_key: "Kunci akses Biteship",
    biteship_webhook_token: "Token webhook Biteship",
    doku_client_id: "Client ID DOKU",
    doku_secret_key: "Secret key DOKU",
    mail_host: "Server email",
    mail_username: "Akun email",
    mail_password: "Sandi email",
};

function SettingsTab({ data }: { data: SettingsData }) {
    const initial: Record<string, string | number | boolean | null> = {};
    Object.entries(data.settings).forEach(([k, v]) => {
        if (v === null || ["string", "number", "boolean"].includes(typeof v)) initial[k] = v as string | number | boolean | null;
    });
    const form = useForm<{ settings: Record<string, string | number | boolean | null> }>({ settings: initial });
    const [banks, setBanks] = useState<Array<{ bank: string; account_number: string; account_holder: string }>>(
        Array.isArray(data.settings.bank_accounts) ? (data.settings.bank_accounts as Array<{ bank: string; account_number: string; account_holder: string }>) : [],
    );
    const set = (k: string, v: string | number | boolean | null) => form.setData("settings", { ...form.data.settings, [k]: v });
    const err = Object.values(form.errors).filter(Boolean)[0];
    const [balance, setBalance] = useState<string | null>(null);

    return (
        <div className="space-y-4">
            <section className={card}>
                <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 className="text-[15px] font-semibold">Saldo Biteship</h2>
                    <button
                        type="button"
                        className={btn.secondary}
                        onClick={() => {
                            setBalance("Memuat...");
                            fetchJson<{ available: boolean; balance: number | null; message: string | null }>(`${BASE}/biteship-balance`)
                                .then((r) => setBalance(r.available && r.balance !== null ? formatRupiah(r.balance) : (r.message ?? "Tidak tersedia")))
                                .catch((e: Error) => setBalance(e.message));
                        }}
                    >
                        <RefreshCw /> Cek saldo
                    </button>
                </div>
                <p className="text-[13px] text-text-muted">{balance ?? "Tekan Cek saldo untuk melihat sisa saldo kurir."}</p>
            </section>

            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((d) => ({ settings: { ...d.settings, bank_accounts: banks } }));
                    form.post(`${BASE}/settings`, { preserveScroll: true, preserveState: true });
                }}
                className="space-y-4"
            >
                {SETTING_GROUPS.map((g) => (
                    <section key={g.title} className={card}>
                        <h2 className="mb-3 text-[15px] font-semibold">{g.title}</h2>
                        <div className="grid gap-3 sm:grid-cols-2">
                            {g.fields.map((f) => {
                                const v = form.data.settings[f.key];
                                if (f.type === "bool") {
                                    return (
                                        <label key={f.key} className="flex items-center gap-2 text-[13px]">
                                            <input type="checkbox" checked={Boolean(v)} onChange={(e) => set(f.key, e.target.checked)} />
                                            {f.label}
                                        </label>
                                    );
                                }
                                return (
                                    <div key={f.key} className={f.type === "textarea" ? "sm:col-span-2" : ""}>
                                        <label className={label}>{f.label}</label>
                                        {f.type === "textarea" ? (
                                            <textarea className={textarea} rows={2} value={(v as string) ?? ""} onChange={(e) => set(f.key, e.target.value)} />
                                        ) : f.type === "select" ? (
                                            <select className={input} value={(v as string) ?? ""} onChange={(e) => set(f.key, e.target.value)}>
                                                <option value="">Belum dipilih</option>
                                                {f.options?.map((o) => (
                                                    <option key={o.value} value={o.value}>{o.label}</option>
                                                ))}
                                            </select>
                                        ) : (
                                            <input
                                                type={f.type}
                                                className={input}
                                                value={v === null || v === undefined ? "" : String(v)}
                                                onChange={(e) => set(f.key, f.type === "number" ? (e.target.value === "" ? null : Number(e.target.value)) : e.target.value)}
                                            />
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                        {g.title === "Pesanan dan pembayaran" && (
                            <div className="mt-4 space-y-2">
                                <p className={label}>Rekening transfer manual</p>
                                {banks.map((b, i) => (
                                    <div key={i} className="grid gap-2 sm:grid-cols-[1fr_1fr_1fr_auto]">
                                        <input className={input} value={b.bank} onChange={(e) => setBanks(banks.map((x, j) => (j === i ? { ...x, bank: e.target.value } : x)))} placeholder="Bank" />
                                        <input className={input} value={b.account_number} onChange={(e) => setBanks(banks.map((x, j) => (j === i ? { ...x, account_number: e.target.value } : x)))} placeholder="Nomor rekening" />
                                        <input className={input} value={b.account_holder} onChange={(e) => setBanks(banks.map((x, j) => (j === i ? { ...x, account_holder: e.target.value } : x)))} placeholder="Atas nama" />
                                        <button type="button" className={btn.ghost} onClick={() => setBanks(banks.filter((_, j) => j !== i))} aria-label="Hapus rekening">
                                            <Trash2 />
                                        </button>
                                    </div>
                                ))}
                                <button type="button" className={btn.secondary} onClick={() => setBanks([...banks, { bank: "", account_number: "", account_holder: "" }])}>
                                    <Plus /> Tambah rekening
                                </button>
                            </div>
                        )}
                    </section>
                ))}
                {err && <p className="text-xs text-rose-700">{err}</p>}
                <button type="submit" className={btn.primary} disabled={form.processing}>
                    Simpan pengaturan ke junso.id
                </button>
            </form>

            <BrandingForm data={data} />
            <BannersForm data={data} />

            <section className={card}>
                <h2 className="mb-1 text-[15px] font-semibold">Kunci rahasia toko</h2>
                <p className="mb-3 text-xs text-text-muted">
                    Demi keamanan, kunci ini tidak ditampilkan dan tidak bisa diubah dari CRM. Ubah langsung di admin junso.id.
                </p>
                <div className="grid gap-1 sm:grid-cols-2">
                    {Object.entries(SECRET_LABELS).map(([k, l]) => (
                        <Row key={k} k={l} v={data.secret_filled[k] ? <Badge tone="bg-emerald-50 text-emerald-800">Sudah diisi</Badge> : <Badge tone="bg-amber-50 text-amber-800">Kosong</Badge>} />
                    ))}
                </div>
            </section>
        </div>
    );
}

function BrandingForm({ data }: { data: SettingsData }) {
    const form = useForm({
        brand_name: data.branding.name ?? "",
        seo_title: data.branding.seo_title ?? "",
        seo_meta_description: data.branding.seo_meta_description ?? "",
        logo: null as File | null,
        favicon: null as File | null,
        share_image: null as File | null,
        remove_logo: false,
        remove_favicon: false,
        remove_share_image: false,
    });
    const err = Object.values(form.errors).filter(Boolean)[0];
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`${BASE}/settings/branding`, {
                    forceFormData: true,
                    preserveScroll: true,
                    onSuccess: () => router.reload({ only: ["data"] }),
                });
            }}
            className={`${card} space-y-3`}
        >
            <h2 className="text-[15px] font-semibold">Branding dan tampilan di Google</h2>
            <div>
                <label className={label}>Nama toko</label>
                <input className={input} value={form.data.brand_name} onChange={(e) => form.setData("brand_name", e.target.value)} maxLength={60} required />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
                <div>
                    <label className={label}>Judul di Google, maks. 70 huruf</label>
                    <input className={input} value={form.data.seo_title} onChange={(e) => form.setData("seo_title", e.target.value)} maxLength={70} />
                </div>
                <div>
                    <label className={label}>Deskripsi di Google, maks. 200 huruf</label>
                    <input className={input} value={form.data.seo_meta_description} onChange={(e) => form.setData("seo_meta_description", e.target.value)} maxLength={200} />
                </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-3">
                <ImagePicker title="Logo" currentUrl={data.branding.logo_url} file={form.data.logo} removed={form.data.remove_logo} onFile={(f) => form.setData("logo", f)} onRemove={(r) => form.setData("remove_logo", r)} />
                <ImagePicker title="Ikon tab, PNG atau ICO" accept="image/png,image/x-icon,.ico" currentUrl={data.branding.favicon_url} file={form.data.favicon} removed={form.data.remove_favicon} onFile={(f) => form.setData("favicon", f)} onRemove={(r) => form.setData("remove_favicon", r)} />
                <ImagePicker title="Gambar saat dibagikan, 1200×630" currentUrl={data.branding.share_image_url} file={form.data.share_image} removed={form.data.remove_share_image} onFile={(f) => form.setData("share_image", f)} onRemove={(r) => form.setData("remove_share_image", r)} />
            </div>
            {err && <p className="text-xs text-rose-700">{err}</p>}
            <button type="submit" className={btn.primary} disabled={form.processing}>
                {form.processing ? "Mengunggah..." : "Simpan branding"}
            </button>
        </form>
    );
}

function BannersForm({ data }: { data: SettingsData }) {
    const form = useForm({
        banners: data.hero_banners.map((b) => ({ image: null as File | null, image_path: b.image_path, link: b.link, preview: b.image_url as string | null })),
    });
    const rows = form.data.banners;
    const setRows = (next: typeof rows) => form.setData("banners", next);
    const err = Object.values(form.errors).filter(Boolean)[0];
    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((d) => ({
                    banners: d.banners
                        .filter((b) => b.image || b.image_path)
                        .map((b) => ({ image: b.image, image_path: b.image_path, link: b.link })),
                }));
                form.post(`${BASE}/settings/banners`, {
                    forceFormData: true,
                    preserveScroll: true,
                    onSuccess: () => router.reload({ only: ["data"] }),
                });
            }}
            className={`${card} space-y-3`}
        >
            <h2 className="text-[15px] font-semibold">Banner halaman depan</h2>
            <p className="text-xs text-text-muted">Maksimal 10 banner. Ukuran ideal 1600×600. Kosongkan semua untuk memakai tampilan bawaan.</p>
            {rows.map((r, i) => (
                <div key={i} className="grid items-end gap-2.5 rounded-xl border border-border-subtle p-3 lg:grid-cols-[minmax(0,18rem)_1fr_auto_auto]">
                    <ImagePicker
                        title={`Banner ${i + 1}`}
                        currentUrl={r.preview}
                        file={r.image}
                        removed={false}
                        onFile={(f) => setRows(rows.map((x, j) => (j === i ? { ...x, image: f } : x)))}
                        onRemove={() => setRows(rows.filter((_, j) => j !== i))}
                    />
                    <div>
                        <label className={label}>Link tujuan</label>
                        <input className={input} value={r.link} onChange={(e) => setRows(rows.map((x, j) => (j === i ? { ...x, link: e.target.value } : x)))} placeholder="/katalog" />
                    </div>
                    <div className="flex gap-1">
                        <button type="button" className={btn.ghost} onClick={() => i > 0 && setRows(rows.map((x, j) => (j === i - 1 ? rows[i] : j === i ? rows[i - 1] : x)))} aria-label="Naikkan"><ArrowUp /></button>
                        <button type="button" className={btn.ghost} onClick={() => i < rows.length - 1 && setRows(rows.map((x, j) => (j === i + 1 ? rows[i] : j === i ? rows[i + 1] : x)))} aria-label="Turunkan"><ArrowDown /></button>
                    </div>
                    <button type="button" className={btn.ghost} onClick={() => setRows(rows.filter((_, j) => j !== i))} aria-label="Hapus banner"><Trash2 /></button>
                </div>
            ))}
            {err && <p className="text-xs text-rose-700">{err}</p>}
            <div className="flex flex-wrap gap-2">
                <button type="button" className={btn.secondary} disabled={rows.length >= 10} onClick={() => setRows([...rows, { image: null, image_path: "", link: "", preview: null }])}>
                    <Plus /> Tambah banner
                </button>
                <button type="submit" className={btn.primary} disabled={form.processing}>
                    {form.processing ? "Mengunggah..." : "Simpan banner"}
                </button>
            </div>
        </form>
    );
}

// ------------------------------------------------------------------ Halaman

export default function WebsiteAdminIndex({ tab, filters, summary, data, bridgeError }: PageProps) {
    const tabs: Array<{ key: TabKey; label: string; count?: number }> = [
        { key: "pesanan", label: "Pesanan", count: summary?.awaiting_verification },
        { key: "produk", label: "Produk" },
        { key: "skin-club", label: "Skin Club", count: summary?.memberships_pending },
        { key: "member", label: "Member dan Poin" },
        { key: "voucher", label: "Voucher" },
        { key: "testimoni", label: "Testimoni" },
        { key: "halaman", label: "Halaman" },
        { key: "pengaturan", label: "Pengaturan Toko" },
    ];
    const d = data as never;

    return (
        <>
            <Head title="Admin Website junso.id" />
            <div className="space-y-4">
                <PageHeader
                    context="Website junso.id"
                    title="Admin Website"
                    description="Urus pembayaran, produk, Skin Club, poin, voucher, testimoni, halaman, dan pengaturan toko junso.id langsung dari CRM."
                />

                {summary && (
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5 [&>*:last-child]:col-span-2 sm:[&>*:last-child]:col-span-1">
                        {[
                            { k: "Perlu cek bukti transfer", v: summary.awaiting_verification, href: { tab: "pesanan", status: "menunggu_verifikasi" }, warn: summary.awaiting_verification > 0 },
                            { k: "Menunggu bayar", v: summary.awaiting_payment, href: { tab: "pesanan", status: "menunggu_pembayaran" } },
                            { k: "Perlu dikirim", v: summary.processing, href: { tab: "pesanan", status: "diproses" } },
                            { k: "Sedang dikirim", v: summary.shipped, href: { tab: "pesanan", status: "dikirim" } },
                            { k: "Skin Club menunggu", v: summary.memberships_pending, href: { tab: "skin-club", status: "pending" }, warn: summary.memberships_pending > 0 },
                        ].map((s) => (
                            <button
                                key={s.k}
                                type="button"
                                onClick={() => go(s.href)}
                                className={`rounded-xl border px-3 py-2 text-left transition-colors hover:border-navy/30 ${s.warn ? "border-amber-200 bg-amber-50/60" : "border-border-subtle bg-surface"}`}
                            >
                                <span className="block text-[11px] text-text-muted">{s.k}</span>
                                <span className="text-lg font-semibold tabular-nums">{s.v}</span>
                            </button>
                        ))}
                    </div>
                )}

                <Tabs label="Bagian admin website" tabs={tabs} value={tab} onChange={(next) => go({ tab: next })} />

                {bridgeError ? (
                    <div className="flex gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-[13px] text-amber-900">
                        <TriangleAlert className="mt-0.5 h-4 w-4 shrink-0" />
                        <span>{bridgeError}</span>
                    </div>
                ) : data ? (
                    <>
                        {tab === "pesanan" && <OrdersTab data={d} filters={filters} />}
                        {tab === "produk" && <ProductsTab data={d} filters={filters} />}
                        {tab === "skin-club" && <SkinClubTab data={d} filters={filters} />}
                        {tab === "member" && <MembersTab data={d} filters={filters} />}
                        {tab === "voucher" && <VouchersTab data={d} />}
                        {tab === "testimoni" && <TestimonialsTab data={d} />}
                        {tab === "halaman" && <PagesTab data={d} />}
                        {tab === "pengaturan" && <SettingsTab data={d} />}
                    </>
                ) : null}
            </div>
        </>
    );
}
