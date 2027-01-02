import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    Info,
    Calculator,
    Plus,
    Printer,
    RefreshCw,
    Save,
    Trash2,
    TrendingUp,
    Upload,
    X,
} from "lucide-react";
import { useEffect, useState } from "react";
import { useAccess } from "@/components/activity-feed";
import { BlendedRoasPanel } from "@/components/blended-roas-panel";
import { useConfirmDialog } from "@/components/confirm-dialog";
import {
    btn,
    InfoTip,
    PageHeader,
    SectionCard,
    Segmented,
    Tabs,
    WorkflowStepsBar,
} from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import { channelBadgeClass, formatRupiah } from "@/lib/format";
import type { SharedProps } from "@/types";

type ChannelProfitRow = {
    channel_id: number;
    channel_code: string;
    channel_name: string;
    orders_count: number;
    units_sold: number;
    gross_revenue: number;
    platform_fee: number;
    net_payout: number;
    cogs_total: number;
    packaging_total: number;
    direct_expenses: number;
    net_profit: number;
    connected: boolean;
    last_paid_at: string | null;
};

type SkuProfitRow = {
    id: number;
    sku: string;
    name: string;
    is_bundle: boolean;
    price: number;
    cost_price: number;
    packaging_cost: number;
    raw_cost_price: number;
    raw_packaging_cost: number;
    units_sold: number;
    gross_sales: number;
    total_cogs: number;
    estimated_profit: number;
};

type ExpenseRow = {
    id: number;
    expense_date: string;
    category: string;
    category_label: string;
    channel_id: number | null;
    channel_name: string;
    title: string;
    amount: number;
    note: string | null;
    creator_name: string;
};

type FinanceProps = SharedProps & {
    period: string;
    kpis: {
        gross_revenue: number;
        net_payout: number;
        platform_fees: number;
        discount_total: number;
        cogs_total: number;
        packaging_total: number;
        gross_profit: number;
        expenses_total: number;
        net_profit: number;
        net_margin_pct: number;
        orders_count: number;
        unpaid_sales_amount?: number;
        unpaid_sales_count?: number;
        received_po_total?: number;
        open_po_total?: number;
        missing_cogs_skus: number;
    };
    channelProfitability: ChannelProfitRow[];
    tiktokReconciliation?: {
        connected: boolean;
        total_paid_orders: number;
        reconciled_orders: number;
        pending_orders: number;
    };
    shopeeReconciliation?: {
        connected: boolean;
        total_paid_orders: number;
        reconciled_orders: number;
        pending_orders: number;
    };
    lastPaidOrderAt: string | null;
    skuProfitability: SkuProfitRow[];
    expenseBreakdown: Array<{ category: string; label: string; total: number }>;
    expenses: ExpenseRow[];
    categories: Array<{ value: string; label: string }>;
    channels: Array<{ id: number; code: string; name: string }>;
};

const formatDay = (iso: string) =>
    new Date(iso).toLocaleDateString("id-ID", {
        timeZone: "Asia/Jakarta",
        day: "numeric",
        month: "short",
        year: "numeric",
    });

const PERIODS = [
    { key: "today", label: "Hari ini" },
    { key: "7d", label: "7 hari" },
    { key: "30d", label: "30 hari" },
    { key: "this_month", label: "Bulan ini" },
    { key: "90d", label: "90 hari" },
    { key: "all", label: "Semua" },
];

export default function FinanceErpIndex() {
    const {
        period,
        kpis,
        channelProfitability,
        tiktokReconciliation,
        shopeeReconciliation,
        lastPaidOrderAt,
        skuProfitability,
        expenseBreakdown,
        expenses,
        categories,
        channels,
    } = usePage<FinanceProps>().props;

    const [activeTab, setActiveTab] = useState<
        "overview" | "cogs" | "expenses" | "roas"
    >("overview");
    const [showExpenseModal, setShowExpenseModal] = useState(false);
    const [showImportBankModal, setShowImportBankModal] = useState(false);

    const [costDrafts, setCostDrafts] = useState<
        Record<number, { cost_price: number; packaging_cost: number }>
    >(() =>
        Object.fromEntries(
            skuProfitability.map((s) => [
                s.id,
                {
                    cost_price: s.raw_cost_price,
                    packaging_cost: s.raw_packaging_cost,
                },
            ]),
        ),
    );
    useEffect(() => {
        setCostDrafts(
            Object.fromEntries(
                skuProfitability.map((s) => [
                    s.id,
                    {
                        cost_price: s.raw_cost_price,
                        packaging_cost: s.raw_packaging_cost,
                    },
                ]),
            ),
        );
    }, [skuProfitability]);
    const [savingCosts, setSavingCosts] = useState(false);
    const [reconcilingTikTok, setReconcilingTikTok] = useState(false);
    const [reconcilingShopee, setReconcilingShopee] = useState(false);
    const [deletingExpenseId, setDeletingExpenseId] = useState<number | null>(
        null,
    );
    const { guard } = useAccess();
    const confirmDialog = useConfirmDialog();

    const reconcileTikTokFinance = () => {
        guard("finance.manage", () => {
            router.post(
                "/finance/reconcile-tiktok",
                {},
                {
                    preserveScroll: true,
                    onStart: () => setReconcilingTikTok(true),
                    onFinish: () => setReconcilingTikTok(false),
                },
            );
        });
    };

    const reconcileShopeeFinance = () => {
        guard("finance.manage", () => {
            router.post(
                "/finance/reconcile-shopee",
                {},
                {
                    preserveScroll: true,
                    onStart: () => setReconcilingShopee(true),
                    onFinish: () => setReconcilingShopee(false),
                },
            );
        });
    };

    const switchPeriod = (nextPeriod: string) => {
        router.get(
            "/finance",
            { period: nextPeriod },
            { preserveState: true, replace: true },
        );
    };

    const saveAllCosts = () => {
        guard("finance.manage", () => {
            const items = Object.entries(costDrafts).map(([id, vals]) => ({
                id: Number(id),
                cost_price: Math.max(0, Number(vals.cost_price) || 0),
                packaging_cost: Math.max(0, Number(vals.packaging_cost) || 0),
            }));

            router.put(
                "/finance/sku-costs",
                { items },
                {
                    preserveScroll: true,
                    onStart: () => setSavingCosts(true),
                    onFinish: () => setSavingCosts(false),
                },
            );
        });
    };

    return (
        <>
            <Head title="Keuangan" />
            {confirmDialog.dialog}

            <div className="space-y-4 sm:space-y-6">
                <PageHeader
                    title="Laporan Keuangan"
                    description="Laba bersih riil setelah biaya kanal, HPP, kemasan, dan iklan."
                    actions={
                        <>
                            {tiktokReconciliation?.connected && (
                                <button
                                    type="button"
                                    disabled={reconcilingTikTok}
                                    onClick={reconcileTikTokFinance}
                                    className={btn.secondary}
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${reconcilingTikTok ? "animate-spin" : ""}`}
                                    />
                                    {reconcilingTikTok
                                        ? "Rekonsiliasi..."
                                        : "Rekonsiliasi TikTok"}
                                </button>
                            )}
                            {shopeeReconciliation?.connected && (
                                <button
                                    type="button"
                                    disabled={reconcilingShopee}
                                    onClick={reconcileShopeeFinance}
                                    className={btn.secondary}
                                >
                                    <RefreshCw
                                        className={`h-3.5 w-3.5 ${reconcilingShopee ? "animate-spin" : ""}`}
                                    />
                                    {reconcilingShopee
                                        ? "Rekonsiliasi..."
                                        : "Rekonsiliasi Shopee"}
                                </button>
                            )}
                            <Link
                                href={`/reports/executive-print?period=${period === "7d" || period === "90d" ? "30d" : period}`}
                                className={btn.secondary}
                            >
                                <Printer className="h-3.5 w-3.5" />
                                Cetak PDF
                            </Link>
                            <button
                                type="button"
                                onClick={() => setShowImportBankModal(true)}
                                className={btn.secondary}
                            >
                                <Upload className="h-3.5 w-3.5" />
                                Impor Histori Bank
                            </button>
                            <button
                                type="button"
                                onClick={() => setShowExpenseModal(true)}
                                className={btn.primary}
                            >
                                <Plus />
                                Catat biaya / iklan
                            </button>
                        </>
                    }
                />

                <Segmented
                    options={PERIODS}
                    value={period}
                    onChange={switchPeriod}
                    label="Periode"
                    stretch
                />

                <Tabs
                    label="Bagian laporan"
                    value={activeTab}
                    onChange={setActiveTab}
                    tabs={[
                        { key: "overview", label: "Laba per kanal" },
                        { key: "cogs", label: "HPP produk" },
                        { key: "expenses", label: "Biaya operasional" },
                        { key: "roas", label: "Blended ROAS dan TikTok Ads" },
                    ]}
                />

                {kpis.orders_count === 0 && period !== "all" && (
                    <div className="flex flex-col gap-3 rounded-[10px] border border-border-subtle bg-surface px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-start gap-2.5 text-[13px]">
                            <Info className="mt-0.5 h-4 w-4 shrink-0 text-text-muted" />
                            <p className="text-text-primary">
                                Belum ada pesanan lunas di periode ini, jadi
                                angkanya Rp 0.
                                {lastPaidOrderAt && (
                                    <span className="text-text-muted">
                                        {" "}
                                        Pesanan lunas terakhir:{" "}
                                        {formatDay(lastPaidOrderAt)}.
                                    </span>
                                )}
                            </p>
                        </div>
                        {lastPaidOrderAt && (
                            <button
                                type="button"
                                onClick={() => switchPeriod("all")}
                                className={`${btn.secondary} shrink-0`}
                            >
                                Lihat semua periode
                            </button>
                        )}
                    </div>
                )}

                {kpis.missing_cogs_skus > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-[10px] border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                        <div className="flex items-center gap-2">
                            <AlertTriangle className="h-4 w-4 shrink-0 text-amber-600" />
                            <span>
                                Ada{" "}
                                <strong>
                                    {kpis.missing_cogs_skus} SKU satuan
                                </strong>{" "}
                                yang belum diisi HPP modalnya, sehingga laba
                                terlihat lebih tinggi dari riil.
                            </span>
                        </div>
                        <button
                            type="button"
                            onClick={() => setActiveTab("cogs")}
                            className="rounded-lg bg-amber-600 px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-amber-700"
                        >
                            Isi HPP Sekarang
                        </button>
                    </div>
                )}

                {/* 5 Kartu KPI Utama */}
                <div className="junso-kpi-grid grid grid-cols-2 gap-3 xl:grid-cols-5">
                    <div className="min-w-0 rounded-[10px] border border-border-subtle bg-surface p-3.5 sm:p-4">
                        <p className="text-[11px] font-medium text-text-muted">
                            Omzet Bruto ({kpis.orders_count} order)
                        </p>
                        <p className="tabular-nums mt-1 break-words text-[16px] font-semibold text-text-primary sm:text-xl">
                            {formatRupiah(kpis.gross_revenue)}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Potongan Fee: -{formatRupiah(kpis.platform_fees)}
                        </p>
                    </div>

                    <div className="min-w-0 rounded-[10px] border border-border-subtle bg-surface p-3.5 sm:p-4">
                        <p className="text-[11px] font-medium text-text-muted">
                            Net Payout Kanal
                            <InfoTip text="Dana bersih yang cair ke rekening toko setelah dipotong komisi dan biaya admin marketplace. Klik Rekonsiliasi TikTok untuk angka asli dari statement TikTok." />
                        </p>
                        <p className="tabular-nums mt-1 break-words text-[16px] font-semibold text-navy sm:text-xl">
                            {formatRupiah(kpis.net_payout)}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Dana bersih dari semua toko
                        </p>
                    </div>

                    <div className="min-w-0 rounded-[10px] border border-border-subtle bg-surface p-3.5 sm:p-4">
                        <p className="text-[11px] font-medium text-text-muted">
                            HPP Modal + Kemasan
                            <InfoTip text="Harga Pokok Penjualan, yaitu modal maklon atau produk, ditambah biaya box, bubble wrap, dan kartu packing per unit terjual." />
                        </p>
                        <p className="tabular-nums mt-1 break-words text-[16px] font-semibold text-rose-700 sm:text-xl">
                            {formatRupiah(
                                kpis.cogs_total + kpis.packaging_total,
                            )}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Kemasan: {formatRupiah(kpis.packaging_total)}
                        </p>
                    </div>

                    <div className="min-w-0 rounded-[10px] border border-border-subtle bg-surface p-3.5 sm:p-4">
                        <p className="text-xs font-medium text-text-muted">
                            Biaya Operasional
                        </p>
                        <p className="tabular-nums mt-1 break-words text-[16px] font-semibold text-amber-700 sm:text-xl">
                            {formatRupiah(kpis.expenses_total)}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Laba Kotor: {formatRupiah(kpis.gross_profit)}
                        </p>
                    </div>

                    <div className="col-span-2 rounded-[10px] border border-navy bg-navy p-4 text-white xl:col-span-1">
                        <div className="flex items-center justify-between text-[11px] text-white/80">
                            <span>Laba Bersih Riil</span>
                            <TrendingUp className="h-3.5 w-3.5" />
                        </div>
                        <p className="tabular-nums mt-1 text-[18px] font-semibold sm:text-[20px]">
                            {formatRupiah(kpis.net_profit)}
                        </p>
                        <p className="mt-0.5 text-[11px] font-semibold text-white/90">
                            Net Margin: {kpis.net_margin_pct}%
                        </p>
                    </div>
                </div>

                {/* Strip Penjualan Lunas/Belum Lunas dan Pembelian PO (selaras Dashboard Accurate) */}
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <div className="rounded-[10px] border border-border-subtle bg-surface p-4 shadow-xs">
                        <div className="flex items-center justify-between text-xs font-semibold text-text-primary">
                            <span>Penjualan</span>
                            <span className="text-[11px] font-medium text-text-muted">
                                Lunas vs Belum Lunas
                            </span>
                        </div>
                        <div className="mt-3 grid grid-cols-2 gap-3 text-xs">
                            <div>
                                <p className="text-[11px] text-text-muted">
                                    Faktur Lunas ({kpis.orders_count} order)
                                </p>
                                <p className="tabular-nums mt-0.5 text-sm font-semibold text-emerald-700">
                                    {formatRupiah(kpis.gross_revenue)}
                                </p>
                            </div>
                            <div className="text-right">
                                <p className="text-[11px] text-text-muted">
                                    Belum Lunas ({kpis.unpaid_sales_count ?? 0}{" "}
                                    order)
                                </p>
                                <p className="tabular-nums mt-0.5 text-sm font-semibold text-rose-700">
                                    {formatRupiah(
                                        kpis.unpaid_sales_amount ?? 0,
                                    )}
                                </p>
                            </div>
                        </div>
                        <div className="mt-2.5 flex h-2.5 w-full overflow-hidden rounded-full bg-surface-muted">
                            {kpis.gross_revenue +
                                (kpis.unpaid_sales_amount ?? 0) >
                            0 ? (
                                <>
                                    <div
                                        className="h-full bg-emerald-600"
                                        style={{
                                            width: `${Math.round((kpis.gross_revenue / (kpis.gross_revenue + (kpis.unpaid_sales_amount ?? 0))) * 100)}%`,
                                        }}
                                    />
                                    <div
                                        className="h-full bg-rose-500"
                                        style={{
                                            width: `${100 - Math.round((kpis.gross_revenue / (kpis.gross_revenue + (kpis.unpaid_sales_amount ?? 0))) * 100)}%`,
                                        }}
                                    />
                                </>
                            ) : (
                                <div className="h-full w-full bg-slate-200" />
                            )}
                        </div>
                    </div>

                    <div className="rounded-[10px] border border-border-subtle bg-surface p-4 shadow-xs">
                        <div className="flex items-center justify-between text-xs font-semibold text-text-primary">
                            <span>Pembelian Gudang Maklon</span>
                            <span className="text-[11px] font-medium text-text-muted">
                                PO Diterima vs Berjalan
                            </span>
                        </div>
                        <div className="mt-3 grid grid-cols-2 gap-3 text-xs">
                            <div>
                                <p className="text-[11px] text-text-muted">
                                    PO Diterima
                                </p>
                                <p className="tabular-nums mt-0.5 text-sm font-semibold text-emerald-700">
                                    {formatRupiah(kpis.received_po_total ?? 0)}
                                </p>
                            </div>
                            <div className="text-right">
                                <p className="text-[11px] text-text-muted">
                                    PO Menunggu Kirim
                                </p>
                                <p className="tabular-nums mt-0.5 text-sm font-semibold text-amber-700">
                                    {formatRupiah(kpis.open_po_total ?? 0)}
                                </p>
                            </div>
                        </div>
                        <div className="mt-2.5 flex h-2.5 w-full overflow-hidden rounded-full bg-surface-muted">
                            {(kpis.received_po_total ?? 0) +
                                (kpis.open_po_total ?? 0) >
                            0 ? (
                                <>
                                    <div
                                        className="h-full bg-emerald-600"
                                        style={{
                                            width: `${Math.round(((kpis.received_po_total ?? 0) / ((kpis.received_po_total ?? 0) + (kpis.open_po_total ?? 0))) * 100)}%`,
                                        }}
                                    />
                                    <div
                                        className="h-full bg-amber-500"
                                        style={{
                                            width: `${100 - Math.round(((kpis.received_po_total ?? 0) / ((kpis.received_po_total ?? 0) + (kpis.open_po_total ?? 0))) * 100)}%`,
                                        }}
                                    />
                                </>
                            ) : (
                                <div className="h-full w-full bg-slate-200" />
                            )}
                        </div>
                    </div>
                </div>

                {activeTab === "overview" && (
                    <div className="space-y-3.5">
                        <SectionCard title="Profitabilitas per Kanal Penjualan">
                            <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                                {channelProfitability.map((ch) => (
                                    <div
                                        key={ch.channel_id}
                                        className="rounded-[10px] border border-border-subtle bg-surface-muted/40 p-4"
                                    >
                                        <div className="flex items-center justify-between gap-2">
                                            <span
                                                className={`rounded-md border px-2 py-0.5 text-[11px] font-semibold ${channelBadgeClass(ch.channel_code)}`}
                                            >
                                                {ch.channel_name}
                                            </span>
                                            <span className="tabular-nums text-[11px] font-semibold text-text-muted">
                                                {ch.orders_count} order ·{" "}
                                                {ch.units_sold} pcs
                                            </span>
                                        </div>
                                        {ch.channel_code === "tiktok" &&
                                            tiktokReconciliation &&
                                            tiktokReconciliation.total_paid_orders >
                                                0 && (
                                                <p className="mt-1 text-[11px] font-medium text-navy">
                                                    Fee TikTok:{" "}
                                                    {
                                                        tiktokReconciliation.reconciled_orders
                                                    }
                                                    /
                                                    {
                                                        tiktokReconciliation.total_paid_orders
                                                    }{" "}
                                                    pesanan memakai angka resmi
                                                    TikTok
                                                    {tiktokReconciliation.pending_orders >
                                                    0
                                                        ? ` · ${tiktokReconciliation.pending_orders} menunggu data potongan TikTok`
                                                        : ""}
                                                </p>
                                            )}
                                        {ch.channel_code === "shopee" &&
                                            shopeeReconciliation &&
                                            shopeeReconciliation.total_paid_orders >
                                                0 && (
                                                <p className="mt-1 text-[11px] font-medium text-navy">
                                                    Escrow Shopee:{" "}
                                                    {
                                                        shopeeReconciliation.reconciled_orders
                                                    }
                                                    /
                                                    {
                                                        shopeeReconciliation.total_paid_orders
                                                    }{" "}
                                                    pesanan memakai angka escrow
                                                    resmi
                                                    {shopeeReconciliation.pending_orders >
                                                    0
                                                        ? ` · ${shopeeReconciliation.pending_orders} menunggu escrow`
                                                        : ""}
                                                </p>
                                            )}

                                        <div className="mt-3 space-y-1.5 text-xs tabular-nums">
                                            <LineRow
                                                label="Omzet Bruto"
                                                value={formatRupiah(
                                                    ch.gross_revenue,
                                                )}
                                            />
                                            <LineRow
                                                label="Fee Marketplace"
                                                value={`-${formatRupiah(ch.platform_fee)}`}
                                                tone="muted"
                                            />
                                            <LineRow
                                                label="Net Payout"
                                                value={formatRupiah(
                                                    ch.net_payout,
                                                )}
                                                bold
                                            />
                                            <LineRow
                                                label="HPP + Kemasan"
                                                value={`-${formatRupiah(ch.cogs_total + ch.packaging_total)}`}
                                                tone="muted"
                                            />
                                            <LineRow
                                                label="Iklan / Biaya Kanal"
                                                value={`-${formatRupiah(ch.direct_expenses)}`}
                                                tone="muted"
                                            />
                                            <div className="flex items-center justify-between border-t border-border-subtle pt-2">
                                                <span className="font-semibold text-text-primary">
                                                    Profit Kanal
                                                </span>
                                                <span
                                                    className={`text-sm font-semibold ${ch.net_profit >= 0 ? "text-emerald-700" : "text-rose-700"}`}
                                                >
                                                    {formatRupiah(
                                                        ch.net_profit,
                                                    )}
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </SectionCard>
                    </div>
                )}

                {activeTab === "cogs" && (
                    <SectionCard
                        title="Modal Produk dan Margin"
                        subtitle="Paket Bundle otomatis menjumlahkan modal HPP komponen penyusunnya."
                        action={
                            <button
                                type="button"
                                disabled={savingCosts}
                                onClick={saveAllCosts}
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <Save className="h-3.5 w-3.5" />
                                {savingCosts
                                    ? "Menyimpan..."
                                    : "Simpan Semua HPP"}
                            </button>
                        }
                    >
                        <div className="space-y-3 md:hidden">
                            {skuProfitability.length === 0 ? (
                                <div className="rounded-xl border border-border-subtle bg-surface-muted/40 p-6 text-center text-xs text-text-muted">
                                    Belum ada SKU aktif untuk diatur HPP-nya.
                                </div>
                            ) : (
                                skuProfitability.map((s) => (
                                    <div
                                        key={s.id}
                                        className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3 text-xs"
                                    >
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <span className="font-mono font-semibold text-navy">
                                                {s.sku}
                                            </span>
                                            <p className="font-semibold text-text-primary">
                                                {s.name}
                                            </p>
                                            <p className="text-[11px] text-text-muted">
                                                Jual {formatRupiah(s.price)} ·{" "}
                                                {s.units_sold} pcs terjual
                                            </p>
                                        </div>
                                        <span className="tabular-nums font-semibold text-emerald-700">
                                            {formatRupiah(s.estimated_profit)}
                                        </span>
                                    </div>
                                    <div className="mt-2.5 grid grid-cols-2 gap-2">
                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                HPP Modal (Rp)
                                            </label>
                                            <input
                                                type="number"
                                                min={0}
                                                disabled={s.is_bundle}
                                                value={
                                                    s.is_bundle
                                                        ? s.cost_price
                                                        : (costDrafts[s.id]
                                                              ?.cost_price ?? 0)
                                                }
                                                onChange={(e) =>
                                                    setCostDrafts((prev) => ({
                                                        ...prev,
                                                        [s.id]: {
                                                            cost_price: Number(
                                                                e.target.value,
                                                            ),
                                                            packaging_cost:
                                                                prev[s.id]
                                                                    ?.packaging_cost ??
                                                                0,
                                                        },
                                                    }))
                                                }
                                                className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy disabled:bg-surface-muted"
                                            />
                                        </div>
                                        <div>
                                            <label className="mb-1 block text-[11px] font-semibold text-text-muted">
                                                Kemasan/Box (Rp)
                                            </label>
                                            <input
                                                type="number"
                                                min={0}
                                                value={
                                                    costDrafts[s.id]
                                                        ?.packaging_cost ?? 0
                                                }
                                                onChange={(e) =>
                                                    setCostDrafts((prev) => ({
                                                        ...prev,
                                                        [s.id]: {
                                                            cost_price:
                                                                prev[s.id]
                                                                    ?.cost_price ??
                                                                0,
                                                            packaging_cost:
                                                                Number(
                                                                    e.target
                                                                        .value,
                                                                ),
                                                        },
                                                    }))
                                                }
                                                className="w-full rounded-lg border border-border-subtle bg-surface px-2.5 py-1.5 text-xs outline-none focus:border-navy"
                                            />
                                        </div>
                                    </div>
                                </div>
                                ))
                            )}
                        </div>

                        <div className="hidden overflow-x-auto md:block">
                            <table className="w-full text-left text-xs">
                                <thead className="border-b border-border-subtle text-[11px] font-semibold text-text-muted">
                                    <tr>
                                        <th className="py-2 pr-3">Produk</th>
                                        <th className="px-2 py-2 text-right">
                                            Harga Jual
                                        </th>
                                        <th className="px-2 py-2 text-right">
                                            HPP Modal (Rp)
                                        </th>
                                        <th className="px-2 py-2 text-right">
                                            Biaya Kemasan (Rp)
                                        </th>
                                        <th className="px-2 py-2 text-right">
                                            Terjual
                                        </th>
                                        <th className="py-2 pl-2 text-right">
                                            Est. Profit
                                        </th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-border-subtle tabular-nums">
                                    {skuProfitability.map((s) => (
                                        <tr key={s.id}>
                                            <td className="py-2.5 pr-3">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="font-mono font-semibold text-navy">
                                                        {s.sku}
                                                    </span>
                                                    {s.is_bundle && (
                                                        <span className="rounded border border-indigo-200 bg-indigo-50 px-1.5 py-0.5 text-[11px] font-semibold text-navy">
                                                            Bundle
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="text-[11px] text-text-muted">
                                                    {s.name}
                                                </p>
                                            </td>
                                            <td className="px-2 py-2.5 text-right font-semibold">
                                                {formatRupiah(s.price)}
                                            </td>
                                            <td className="px-2 py-2.5 text-right">
                                                <input
                                                    type="number"
                                                    min={0}
                                                    disabled={s.is_bundle}
                                                    value={
                                                        s.is_bundle
                                                            ? s.cost_price
                                                            : (costDrafts[s.id]
                                                                  ?.cost_price ??
                                                              0)
                                                    }
                                                    onChange={(e) =>
                                                        setCostDrafts(
                                                            (prev) => ({
                                                                ...prev,
                                                                [s.id]: {
                                                                    cost_price:
                                                                        Number(
                                                                            e
                                                                                .target
                                                                                .value,
                                                                        ),
                                                                    packaging_cost:
                                                                        prev[
                                                                            s.id
                                                                        ]
                                                                            ?.packaging_cost ??
                                                                        0,
                                                                },
                                                            }),
                                                        )
                                                    }
                                                    className="w-28 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-right text-xs outline-none focus:border-navy disabled:bg-surface-muted"
                                                />
                                            </td>
                                            <td className="px-2 py-2.5 text-right">
                                                <input
                                                    type="number"
                                                    min={0}
                                                    value={
                                                        costDrafts[s.id]
                                                            ?.packaging_cost ??
                                                        0
                                                    }
                                                    onChange={(e) =>
                                                        setCostDrafts(
                                                            (prev) => ({
                                                                ...prev,
                                                                [s.id]: {
                                                                    cost_price:
                                                                        prev[
                                                                            s.id
                                                                        ]
                                                                            ?.cost_price ??
                                                                        0,
                                                                    packaging_cost:
                                                                        Number(
                                                                            e
                                                                                .target
                                                                                .value,
                                                                        ),
                                                                },
                                                            }),
                                                        )
                                                    }
                                                    className="w-24 rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-right text-xs outline-none focus:border-navy"
                                                />
                                            </td>
                                            <td className="px-2 py-2.5 text-right">
                                                {s.units_sold} pcs
                                            </td>
                                            <td
                                                className={`py-2.5 pl-2 text-right font-semibold ${s.estimated_profit >= 0 ? "text-emerald-700" : "text-rose-700"}`}
                                            >
                                                {formatRupiah(
                                                    s.estimated_profit,
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </SectionCard>
                )}

                {activeTab === "expenses" && (
                    <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-12">
                        <SectionCard
                            title="Ringkasan per Kategori"
                            className="lg:col-span-4"
                        >
                            {expenseBreakdown.length === 0 ? (
                                <p className="py-6 text-center text-xs text-text-muted">
                                    Belum ada biaya tercatat di periode ini.
                                </p>
                            ) : (
                                <div className="space-y-2.5 text-xs">
                                    {expenseBreakdown.map((b) => (
                                        <div
                                            key={b.category}
                                            className="flex items-center justify-between rounded-xl bg-surface-muted/60 px-3 py-2"
                                        >
                                            <span className="font-semibold text-text-primary">
                                                {b.label}
                                            </span>
                                            <span className="tabular-nums font-semibold text-rose-700">
                                                {formatRupiah(b.total)}
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </SectionCard>

                        <SectionCard
                            title="Buku Catatan Pengeluaran"
                            className="lg:col-span-8"
                        >
                            {expenses.length === 0 ? (
                                <p className="py-8 text-center text-xs text-text-muted">
                                    Klik “Catat Biaya / Iklan” di kanan atas
                                    untuk menambahkan biaya ads, box packing,
                                    atau maklon.
                                </p>
                            ) : (
                                <div className="divide-y divide-border-subtle text-xs">
                                    {expenses.map((exp) => (
                                        <div
                                            key={exp.id}
                                            className="flex flex-wrap items-center justify-between gap-2 py-3"
                                        >
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <span className="font-mono text-[11px] font-semibold text-text-muted">
                                                        {exp.expense_date}
                                                    </span>
                                                    <span className="rounded border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-semibold">
                                                        {exp.category_label}
                                                    </span>
                                                    <span className="text-[11px] font-semibold text-navy">
                                                        {exp.channel_name}
                                                    </span>
                                                </div>
                                                <p className="mt-1 font-semibold text-text-primary">
                                                    {exp.title}
                                                </p>
                                                {exp.note && (
                                                    <p className="text-[11px] text-text-muted">
                                                        {exp.note}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="flex items-center gap-3">
                                                <span className="tabular-nums text-sm font-semibold text-rose-700">
                                                    -{formatRupiah(exp.amount)}
                                                </span>
                                                <button
                                                    type="button"
                                                    disabled={deletingExpenseId === exp.id}
                                                    onClick={() =>
                                                        guard("finance.manage", () => {
                                                            void confirmDialog
                                                                .ask({
                                                                    title: "Hapus Catatan Pengeluaran",
                                                                    message: `Hapus catatan biaya "${exp.title}" (${formatRupiah(exp.amount)})? Tindakan ini tidak bisa dibatalkan.`,
                                                                    confirmLabel:
                                                                        "Hapus Catatan",
                                                                    danger: true,
                                                                })
                                                                .then((ok) => {
                                                                    if (!ok) {
                                                                        return;
                                                                    }
                                                                    router.delete(
                                                                        `/finance/expenses/${exp.id}`,
                                                                        {
                                                                            preserveScroll: true,
                                                                            onStart: () =>
                                                                                setDeletingExpenseId(
                                                                                    exp.id,
                                                                                ),
                                                                            onFinish: () =>
                                                                                setDeletingExpenseId(
                                                                                    null,
                                                                                ),
                                                                        },
                                                                    );
                                                                });
                                                        })
                                                    }
                                                    title="Hapus catatan"
                                                    aria-label={`Hapus catatan ${exp.title}`}
                                                    className="rounded-lg border border-rose-200 p-1.5 text-rose-600 hover:bg-rose-50 disabled:opacity-50"
                                                >
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </SectionCard>
                    </div>
                )}

                {activeTab === "roas" && <BlendedRoasPanel />}

                {showExpenseModal && (
                    <AddExpenseModal
                        categories={categories}
                        channels={channels}
                        onClose={() => setShowExpenseModal(false)}
                    />
                )}

                {showImportBankModal && (
                    <ImportAccurateBankModal
                        onClose={() => setShowImportBankModal(false)}
                    />
                )}
            </div>
        </>
    );
}

function LineRow({
    label,
    value,
    bold = false,
    tone = "normal",
}: {
    label: string;
    value: string;
    bold?: boolean;
    tone?: "normal" | "muted";
}) {
    return (
        <div className="flex items-center justify-between gap-2">
            <span
                className={
                    tone === "muted"
                        ? "text-text-muted"
                        : "font-medium text-text-primary"
                }
            >
                {label}
            </span>
            <span
                className={`${bold ? "font-semibold text-navy" : tone === "muted" ? "text-text-muted" : "font-semibold text-text-primary"}`}
            >
                {value}
            </span>
        </div>
    );
}

function AddExpenseModal({
    categories,
    channels,
    onClose,
}: {
    categories: Array<{ value: string; label: string }>;
    channels: Array<{ id: number; code: string; name: string }>;
    onClose: () => void;
}) {
    const form = useForm({
        expense_date: new Date().toISOString().slice(0, 10),
        voucher_no: "",
        transaction_no: "",
        bank_name: "Pettycash Lisa",
        category: categories[0]?.value ?? "ads_meta",
        channel_id: "" as string | number,
        title: "",
        amount: 0,
        note: "",
    });

    useModalBehavior(true, onClose);
    const errorMsg = Object.values(form.errors).filter(Boolean)[0];

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            channel_id: data.channel_id === "" ? null : Number(data.channel_id),
        }));
        form.post("/finance/expenses", {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Catat Biaya dan Iklan"
            onClick={(e) => {
                if (e.target === e.currentTarget) onClose();
            }}
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        >
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-md space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
            >
                <div className="flex items-center justify-between gap-2 border-b border-border-subtle pb-3">
                    <div className="flex items-center gap-2">
                        <Calculator className="h-4 w-4 text-navy" />
                        <h2 className="text-base font-semibold text-text-primary">
                            Catat Biaya dan Iklan
                        </h2>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                {errorMsg && (
                    <div
                        role="alert"
                        className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-800"
                    >
                        {errorMsg}
                    </div>
                )}

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Tanggal
                        </label>
                        <input
                            type="date"
                            required
                            value={form.data.expense_date}
                            onChange={(e) =>
                                form.setData("expense_date", e.target.value)
                            }
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            No. Bukti
                        </label>
                        <input
                            value={form.data.voucher_no}
                            onChange={(e) =>
                                form.setData("voucher_no", e.target.value)
                            }
                            placeholder="JV.2026.12.00014"
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Nominal Kredit (Rp)
                        </label>
                        <input
                            type="number"
                            required
                            min={1}
                            value={form.data.amount}
                            onChange={(e) =>
                                form.setData("amount", Number(e.target.value))
                            }
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Bank / Kas
                        </label>
                        <input
                            value={form.data.bank_name}
                            onChange={(e) =>
                                form.setData("bank_name", e.target.value)
                            }
                            placeholder="Pettycash Lisa / BCA"
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            No. Trans # (Opsional)
                        </label>
                        <input
                            value={form.data.transaction_no}
                            onChange={(e) =>
                                form.setData("transaction_no", e.target.value)
                            }
                            placeholder="1101010102.2026.12..."
                            className="w-full rounded-lg border border-border-subtle px-3 py-2 font-mono text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        />
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Kategori
                        </label>
                        <select
                            value={form.data.category}
                            onChange={(e) =>
                                form.setData("category", e.target.value)
                            }
                            className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        >
                            {categories.map((c) => (
                                <option key={c.value} value={c.value}>
                                    {c.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="mb-1 block text-xs font-semibold text-text-primary">
                            Terkait Toko (Opsional)
                        </label>
                        <select
                            value={form.data.channel_id}
                            onChange={(e) =>
                                form.setData("channel_id", e.target.value)
                            }
                            className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                        >
                            <option value="">Semua Toko</option>
                            {channels.map((ch) => (
                                <option key={ch.id} value={ch.id}>
                                    {ch.name}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Nama Pengeluaran *
                    </label>
                    <input
                        required
                        value={form.data.title}
                        onChange={(e) => form.setData("title", e.target.value)}
                        placeholder="Contoh: TikTok Ads Paket Acne Care"
                        className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                <div>
                    <label className="mb-1 block text-xs font-semibold text-text-primary">
                        Catatan Tambahan
                    </label>
                    <input
                        value={form.data.note}
                        onChange={(e) => form.setData("note", e.target.value)}
                        placeholder="No. invoice / keterangan singkat"
                        className="w-full rounded-lg border border-border-subtle px-3.5 py-2 text-[14px] sm:text-[13px] outline-none focus:border-navy"
                    />
                </div>

                <div className="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? "Menyimpan..." : "Simpan Biaya"}
                    </button>
                </div>
            </form>
        </div>
    );
}

function ImportAccurateBankModal({ onClose }: { onClose: () => void }) {
    const form = useForm<{ csv_file: File | null }>({
        csv_file: null,
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        form.post("/finance/import-accurate", {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    };

    return (
        <div
            role="dialog"
            aria-modal="true"
            aria-label="Impor Mutasi Bank"
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        >
            <form
                onSubmit={submit}
                className="max-h-[90dvh] w-full max-w-md space-y-4 overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
            >
                <div className="flex items-start justify-between gap-2 border-b border-border-subtle pb-3">
                    <div>
                        <h2 className="text-base font-semibold text-text-primary">
                            Impor Mutasi Bank (Excel)
                        </h2>
                        <p className="mt-1 text-xs leading-relaxed text-text-muted">
                            Unggah file Excel{" "}
                            <strong className="text-text-primary">
                                Histori / Mutasi Bank
                            </strong>
                            . Transaksi keluar (Kredit) otomatis dicatat sebagai
                            pengeluaran sesuai kategori, sedangkan Transfer Bank
                            / Topup dilewati.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="shrink-0 rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                <div>
                    <label className="mb-1.5 block text-xs font-semibold text-text-primary">
                        Pilih File Excel (.xlsx)
                    </label>
                    <input
                        type="file"
                        accept=".xlsx,.csv,.txt"
                        required
                        onChange={(e) =>
                            form.setData(
                                "csv_file",
                                e.target.files?.[0] ?? null,
                            )
                        }
                        className="w-full rounded-lg border border-border-subtle bg-surface-muted/40 px-3 py-2 text-[14px] sm:text-[13px]"
                    />
                    {form.errors.csv_file && (
                        <p className="mt-1 text-xs font-medium text-danger">
                            {form.errors.csv_file}
                        </p>
                    )}
                </div>

                <div className="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        className="rounded-xl border border-border-subtle px-4 py-2 text-xs font-semibold text-text-muted hover:text-text-primary"
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="rounded-xl bg-navy px-4 py-2 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                    >
                        {form.processing ? "Mengimpor..." : "Impor Sekarang"}
                    </button>
                </div>
            </form>
        </div>
    );
}
