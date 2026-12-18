import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    CalendarDays,
    ClipboardCheck,
    ExternalLink,
    MessageSquare,
    Package,
    Plus,
    RefreshCw,
    Truck,
    Upload,
    Users,
} from "lucide-react";
import { useState } from "react";
import { DailyBriefingCard } from "@/components/daily-briefing-card";
import { SalesSnapshotBody } from "@/components/sales-snapshot";
import type { SalesSnapshot } from "@/components/sales-snapshot";
import { LiveMonitorCard } from "@/components/live-monitor";
import type { LiveMonitorData } from "@/components/live-monitor";
import {
    PageHeader,
    RoleOnboardingChecklist,
    SectionCard,
    WorkflowStepsBar,
} from "@/components/ui";
import {
    isStaffNavigablePath,
    RolePersonAvatar,
} from "@/components/owner-note-widgets";
import {
    channelBadgeClass,
    channelColorHex,
    formatDateTime,
    statusBadgeClass,
} from "@/lib/format";
import type { DailyTaskPreview, SharedProps } from "@/types";

type KaryawanDashboardProps = SharedProps & {
    opsKpis: {
        ready_to_ship: number;
        new_orders_today: number;
        tasks_active: number;
        tasks_submitted: number;
        tasks_completed: number;
        low_stock_count: number;
        total_customers: number;
    };
    myTasks: DailyTaskPreview[];
    readyQueue: Array<{
        id: number;
        order_number: string;
        channel_code: string | null;
        channel_name: string | null;
        web_order_url?: string | null;
        buyer_name: string;
        shipping_city: string | null;
        items_count: number;
        status_unified: string;
        status_label: string;
        ordered_at: string;
    }>;
    lowStockItems: Array<{
        id: number;
        sku: string;
        name: string;
        is_bundle: boolean;
        effective_stock: number;
        safety_buffer: number;
    }>;
    topUnitMovers: Array<{
        sku: string;
        product_name: string;
        qty: number;
    }>;
    salesSnapshot?: SalesSnapshot;
    liveMonitor?: LiveMonitorData;
    channelOpsSummary?: Array<{
        code: string;
        label: string;
        orders_count: number;
        ready_count: number;
        units_count: number;
    }>;
    webOpsOverview?: {
        source_url: string;
        products: number;
        variants: number;
        web_stock_total: number;
        orders_total: number;
        units_sold: number;
        customers_count: number;
        active_members: number;
        products_breakdown: Array<{
            id: number;
            sku: string;
            accurate_code: string | null;
            name: string;
            web_stock: number;
            warehouse_stock: number;
        }>;
    };
};

export default function KaryawanDashboard() {
    const {
        auth,
        opsKpis,
        channelOpsSummary = [],
        webOpsOverview,
        myTasks,
        readyQueue,
        lowStockItems,
        topUnitMovers,
        salesSnapshot,
        liveMonitor,
    } = usePage<KaryawanDashboardProps>().props;
    const [syncingAll, setSyncingAll] = useState(false);
    const [shippingOrderId, setShippingOrderId] = useState<number | null>(null);

    const handleSyncAll = () => {
        router.post(
            "/orders/sync-all",
            {},
            {
                preserveScroll: true,
                onStart: () => setSyncingAll(true),
                onFinish: () => setSyncingAll(false),
            },
        );
    };

    const handleShipOrder = (orderId: number) => {
        router.post(
            `/orders/${orderId}/ship`,
            {},
            {
                preserveScroll: true,
                onStart: () => setShippingOrderId(orderId),
                onFinish: () => setShippingOrderId(null),
            },
        );
    };

    return (
        <>
            <Head title="Kerja Hari Ini (Staf)" />

            <div className="space-y-3.5">
                <RoleOnboardingChecklist role="karyawan" />
                <PageHeader
                    title={`Halo, ${(auth.user?.name ?? "").split(" ")[0] || "Tim"}`}
                    description="Pesanan yang perlu dikemas, tugas dari Owner, dan stok yang perlu dicek."
                    actions={
                        <>
                            <button
                                type="button"
                                disabled={syncingAll}
                                onClick={handleSyncAll}
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg bg-navy px-3.5 h-9 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                <RefreshCw
                                    className={`h-3.5 w-3.5 ${syncingAll ? "animate-spin" : ""}`}
                                />
                                {syncingAll
                                    ? "Menyinkronkan…"
                                    : "Sinkron pesanan"}
                            </button>
                            <Link
                                href="/orders?open=manual"
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-border-subtle bg-surface shadow-xs px-3 h-9 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                            >
                                <Plus className="h-4 w-4" />
                                Catat Pesanan
                            </Link>
                            <Link
                                href="/orders?channel=offline_event"
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-border-subtle bg-surface shadow-xs px-3 h-9 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                            >
                                <CalendarDays className="h-4 w-4" />
                                Acara Offline
                            </Link>
                            <Link
                                href="/orders?open=import"
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-border-subtle bg-surface shadow-xs px-3 h-9 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                            >
                                <Upload className="h-4 w-4" />
                                Impor Excel
                            </Link>
                            <Link
                                href="/inventory?open=import"
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-border-subtle bg-surface shadow-xs px-3 h-9 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                            >
                                <Package className="h-4 w-4" />
                                Stok Gudang
                            </Link>
                            <Link
                                href="/tasks"
                                className="inline-flex justify-center items-center gap-1.5 rounded-lg border border-border-subtle bg-surface shadow-xs px-3 h-9 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                            >
                                <ClipboardCheck className="h-4 w-4" />
                                Tugas
                            </Link>
                        </>
                    }
                />

                <WorkflowStepsBar
                    steps={[
                        {
                            step: 1,
                            title: "Tugas Owner",
                            count: opsKpis.tasks_active,
                            countLabel: "aktif",
                            href: "/tasks",
                            tone: "teal",
                        },
                        {
                            step: 2,
                            title: "Paket Siap Kirim",
                            count: opsKpis.ready_to_ship,
                            countLabel: "paket",
                            href: "/orders?status=ready_to_ship",
                            tone: "indigo",
                        },
                        {
                            step: 3,
                            title: "Stok Menipis",
                            count: opsKpis.low_stock_count,
                            countLabel: "produk",
                            href: "/inventory?filter=low_stock",
                            tone: "amber",
                        },
                    ]}
                />

                <DailyBriefingCard role="karyawan" />

                {/* Ringkasan Jumlah Order dan Kemas Per Toko */}
                {channelOpsSummary.length > 0 && (
                    <div className="grid grid-cols-1 divide-y divide-border-subtle overflow-hidden rounded-xl border border-border-subtle bg-surface shadow-xs sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                        {channelOpsSummary.map((ch) => (
                            <Link
                                key={ch.code}
                                href={`/orders?channel=${ch.code}`}
                                className="flex items-center justify-between gap-3 px-4 py-3 transition-colors hover:bg-surface-muted/60"
                            >
                                <div className="min-w-0">
                                    <p className="flex items-center gap-2 text-[13px] font-medium text-text-primary">
                                        <span
                                            className="h-2 w-2 shrink-0 rounded-full"
                                            style={{
                                                backgroundColor:
                                                    channelColorHex(ch.code),
                                            }}
                                        />
                                        {ch.label}
                                    </p>
                                    <p className="mt-0.5 text-xs text-text-muted tabular-nums">
                                        {ch.orders_count} pesanan ·{" "}
                                        {ch.units_count} pcs
                                    </p>
                                </div>
                                <div className="shrink-0 text-right">
                                    <p
                                        className={`text-lg leading-none font-semibold tabular-nums ${ch.ready_count > 0 ? "text-amber-700" : "text-text-primary"}`}
                                    >
                                        {ch.ready_count}
                                    </p>
                                    <p className="mt-1 text-[11px] text-text-muted">
                                        siap kemas
                                    </p>
                                </div>
                            </Link>
                        ))}
                    </div>
                )}

                {/* 4 Ringkasan Angka Operasional */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Link
                        href="/tasks"
                        className="group min-w-0 rounded-2xl border border-border-subtle/90 bg-surface p-4 shadow-xs transition-all duration-150 hover:border-navy/30 hover:shadow-sm sm:p-4.5"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-xs font-medium text-text-muted">
                                Tugas Aktif Saya
                            </p>
                            <span className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-navy ring-1 ring-indigo-200/70 transition-transform group-hover:scale-105">
                                <ClipboardCheck className="h-3.5 w-3.5" />
                            </span>
                        </div>
                        <p className="tabular-nums mt-2 text-2xl font-bold tracking-tight text-text-primary">
                            {opsKpis.tasks_active}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            {opsKpis.tasks_submitted} menunggu dicek ·{" "}
                            {opsKpis.tasks_completed} selesai
                        </p>
                    </Link>

                    <Link
                        href="/orders?status=ready_to_ship"
                        className="group min-w-0 rounded-2xl border border-border-subtle/90 bg-surface p-4 shadow-xs transition-all duration-150 hover:border-navy/30 hover:shadow-sm sm:p-4.5"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-xs font-medium text-text-muted">
                                Paket Siap Dikemas
                            </p>
                            <span className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-amber-50 text-amber-700 ring-1 ring-amber-200/70 transition-transform group-hover:scale-105">
                                <Package className="h-3.5 w-3.5" />
                            </span>
                        </div>
                        <p className="tabular-nums mt-2 text-2xl font-bold tracking-tight text-text-primary">
                            {opsKpis.ready_to_ship}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            {opsKpis.new_orders_today} pesanan baru hari ini
                        </p>
                    </Link>

                    <Link
                        href="/inventory?filter=low_stock"
                        className={`group min-w-0 rounded-2xl border p-4 shadow-xs transition-all duration-150 hover:shadow-sm sm:p-4.5 ${
                            opsKpis.low_stock_count > 0
                                ? "border-rose-200/90 bg-rose-50/35 hover:border-rose-300"
                                : "border-border-subtle/90 bg-surface hover:border-navy/30"
                        }`}
                    >
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-xs font-medium text-text-muted">
                                Barang Hampir Habis
                            </p>
                            <span className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-rose-50 text-rose-600 ring-1 ring-rose-200/70 transition-transform group-hover:scale-105">
                                <AlertTriangle className="h-3.5 w-3.5" />
                            </span>
                        </div>
                        <p className="tabular-nums mt-2 text-2xl font-bold tracking-tight text-rose-700">
                            {opsKpis.low_stock_count}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            Segera cek fisik di rak gudang
                        </p>
                    </Link>

                    <Link
                        href="/customers"
                        className="group min-w-0 rounded-2xl border border-border-subtle/90 bg-surface p-4 shadow-xs transition-all duration-150 hover:border-navy/30 hover:shadow-sm sm:p-4.5"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-xs font-medium text-text-muted">
                                Data Pelanggan
                            </p>
                            <span className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200/70 transition-transform group-hover:scale-105">
                                <Users className="h-3.5 w-3.5" />
                            </span>
                        </div>
                        <p className="tabular-nums mt-2 text-2xl font-bold tracking-tight text-text-primary">
                            {opsKpis.total_customers}
                        </p>
                        <p className="mt-1 text-[11px] text-text-muted">
                            Untuk layanan tanya jawab WA
                        </p>
                    </Link>
                </div>

                {liveMonitor && <LiveMonitorCard initial={liveMonitor} />}

                {webOpsOverview && (
                    <SectionCard
                        title="Katalog dan Stok Live Website junso.id"
                        subtitle={`${webOpsOverview.products} produk · ${webOpsOverview.web_stock_total.toLocaleString("id-ID")} pcs stok di web · ${webOpsOverview.customers_count} akun pelanggan (${webOpsOverview.active_members} member aktif)`}
                        action={
                            <Link
                                href="/inventory"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Kelola Stok →
                            </Link>
                        }
                    >
                        {webOpsOverview.products_breakdown.length > 0 && (
                            <div className="grid grid-cols-2 gap-2 lg:grid-cols-4">
                                {webOpsOverview.products_breakdown.map(
                                    (item) => (
                                        <Link
                                            key={item.id}
                                            href={`/inventory?search=${encodeURIComponent(item.sku)}`}
                                            className="rounded-xl border border-border-subtle bg-surface-muted/40 p-2.5 transition-colors hover:border-navy/30"
                                        >
                                            <div className="flex items-center justify-between gap-1">
                                                <span className="font-mono text-[11px] font-semibold text-navy">
                                                    {item.sku}
                                                </span>
                                                <span className="tabular-nums text-[11px] font-semibold text-text-muted">
                                                    Web: {item.web_stock}
                                                </span>
                                            </div>
                                            <p className="mt-1 truncate text-xs font-semibold text-text-primary">
                                                {item.name}
                                            </p>
                                            <p className="tabular-nums mt-0.5 text-[11px] text-text-muted">
                                                Stok Gudang:{" "}
                                                <strong className="text-text-primary">
                                                    {item.warehouse_stock}
                                                </strong>{" "}
                                                pcs
                                            </p>
                                        </Link>
                                    ),
                                )}
                            </div>
                        )}
                    </SectionCard>
                )}

                <div className="grid grid-cols-1 gap-3.5 lg:grid-cols-12">
                    <SectionCard
                        title="Tugas dari Owner"
                        className="lg:col-span-6"
                        action={
                            <Link
                                href="/tasks"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Semua →
                            </Link>
                        }
                    >
                        {myTasks.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Belum ada tugas.
                            </p>
                        ) : (
                            <div className="space-y-3">
                                {myTasks.map((t) => (
                                    <div
                                        key={t.id}
                                        className="rounded-xl border border-border-subtle bg-surface-muted/40 p-3.5"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="rounded border border-border-subtle bg-surface px-2 py-0.5 text-[11px] font-semibold text-navy">
                                                    {t.status_label}
                                                </span>
                                                {t.is_pinned_note && (
                                                    <span className="rounded border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[11px] font-semibold text-navy">
                                                        Note Penting
                                                    </span>
                                                )}
                                            </div>
                                            <span className="inline-flex items-center gap-1.5 text-[11px] font-semibold text-text-muted">
                                                {typeof t.proof_count ===
                                                    "number" &&
                                                    t.proof_count > 0 && (
                                                        <span className="tabular-nums rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[11px] font-semibold text-emerald-700">
                                                            {t.proof_count}{" "}
                                                            bukti
                                                        </span>
                                                    )}
                                                <MessageSquare className="h-3 w-3 text-navy" />
                                                {t.messages_count}
                                            </span>
                                        </div>
                                        <div className="mt-1.5 flex items-start gap-2.5">
                                            <RolePersonAvatar
                                                variant="owner"
                                                avatarUrl={t.creator_avatar_url}
                                                preset={t.creator_avatar_preset}
                                                size="sm"
                                                title={`Dari ${t.creator_name}`}
                                            />
                                            <div className="min-w-0 flex-1">
                                                <p className="text-xs font-semibold text-text-primary">
                                                    {t.title}
                                                </p>
                                                {t.description && (
                                                    <p className="mt-0.5 line-clamp-2 text-[11px] text-text-muted">
                                                        {t.description}
                                                    </p>
                                                )}
                                                <p className="mt-1 text-[11px] text-text-muted">
                                                    {t.task_date}
                                                    {t.due_time
                                                        ? ` · Batas ${t.due_time} WIB`
                                                        : ""}{" "}
                                                    · Dari {t.creator_name}
                                                </p>
                                            </div>
                                        </div>

                                        <div className="mt-3 flex flex-wrap gap-1.5">
                                            {t.status !== "in_progress" &&
                                                t.status !== "completed" && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.patch(
                                                                `/tasks/${t.id}/status`,
                                                                {
                                                                    status: "in_progress",
                                                                },
                                                            )
                                                        }
                                                        className="rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-[11px] font-semibold text-sky-700"
                                                    >
                                                        Kerjakan
                                                    </button>
                                                )}
                                            {t.status !== "submitted" &&
                                                t.status !== "completed" && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.patch(
                                                                `/tasks/${t.id}/status`,
                                                                {
                                                                    status: "submitted",
                                                                },
                                                            )
                                                        }
                                                        className="rounded-lg bg-navy px-3 py-1 text-[11px] font-semibold text-white"
                                                    >
                                                        Selesai
                                                    </button>
                                                )}
                                            {isStaffNavigablePath(
                                                t.source_path,
                                            ) &&
                                                t.source_path &&
                                                t.source_label && (
                                                    <Link
                                                        href={t.source_path}
                                                        className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-navy"
                                                    >
                                                        {t.source_label}
                                                    </Link>
                                                )}
                                            <Link
                                                href={`/tasks?task=${t.id}`}
                                                className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-primary"
                                            >
                                                Balas
                                            </Link>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Paket Siap Kirim"
                        className="lg:col-span-6"
                        action={
                            <Link
                                href="/orders"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Semua →
                            </Link>
                        }
                    >
                        {readyQueue.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Semua paket siap kirim sudah diproses.
                            </p>
                        ) : (
                            <div className="divide-y divide-border-subtle">
                                {readyQueue.map((order) => (
                                    <div
                                        key={order.id}
                                        className="flex flex-wrap items-center justify-between gap-3 py-3"
                                    >
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Link
                                                    href={`/orders/${order.id}`}
                                                    className="font-mono text-xs font-semibold text-navy hover:underline"
                                                >
                                                    {order.order_number}
                                                </Link>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold ${channelBadgeClass(order.channel_code)}`}
                                                >
                                                    {order.channel_name}
                                                </span>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[11px] font-semibold ${statusBadgeClass(order.status_unified)}`}
                                                >
                                                    {order.status_label}
                                                </span>
                                            </div>
                                            <p className="mt-0.5 text-xs text-text-muted">
                                                {order.buyer_name} (
                                                {order.shipping_city || "—"}) ·{" "}
                                                {order.items_count} barang ·{" "}
                                                {formatDateTime(
                                                    order.ordered_at,
                                                )}
                                            </p>
                                        </div>

                                        {order.status_unified ===
                                            "ready_to_ship" &&
                                            (order.channel_code ===
                                            "web_junso" ? (
                                                order.web_order_url ? (
                                                    <a
                                                        href={
                                                            order.web_order_url
                                                        }
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="inline-flex shrink-0 items-center gap-1 rounded-lg border border-border-subtle bg-surface px-3 py-1.5 text-[11px] font-semibold text-navy hover:bg-surface-muted"
                                                    >
                                                        <ExternalLink className="h-3.5 w-3.5" />
                                                        Kirim di Web
                                                    </a>
                                                ) : (
                                                    <Link
                                                        href={`/orders/${order.id}`}
                                                        className="inline-flex shrink-0 items-center gap-1 rounded-lg border border-border-subtle px-3 py-1.5 text-[11px] font-semibold text-text-primary"
                                                    >
                                                        Rincian
                                                    </Link>
                                                )
                                            ) : (
                                                <button
                                                    type="button"
                                                    disabled={
                                                        shippingOrderId ===
                                                        order.id
                                                    }
                                                    onClick={() =>
                                                        handleShipOrder(
                                                            order.id,
                                                        )
                                                    }
                                                    className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-navy px-3 py-1.5 text-[11px] font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                                                >
                                                    <Truck className="h-3.5 w-3.5" />
                                                    {shippingOrderId ===
                                                    order.id
                                                        ? "Memproses..."
                                                        : "Buat Resi"}
                                                </button>
                                            ))}
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>

                <div
                    className={`grid grid-cols-1 gap-3.5 ${salesSnapshot ? "lg:grid-cols-3" : "lg:grid-cols-2"}`}
                >
                    <SectionCard
                        title="Stok Hampir Habis"
                        action={
                            <Link
                                href="/inventory"
                                className="text-xs font-semibold text-navy hover:underline"
                            >
                                Stok Gudang →
                            </Link>
                        }
                    >
                        {lowStockItems.length === 0 ? (
                            <p className="py-4 text-xs text-text-muted">
                                Semua stok aman.
                            </p>
                        ) : (
                            <div className="space-y-2">
                                {lowStockItems.map((item) => (
                                    <div
                                        key={item.id}
                                        className="flex items-center justify-between rounded-xl border border-border-subtle px-3 py-2 text-xs"
                                    >
                                        <span className="truncate pr-2 font-semibold">
                                            {item.sku} — {item.name}
                                        </span>
                                        <span className="shrink-0 tabular-nums font-semibold whitespace-nowrap text-rose-700">
                                            Sisa {item.effective_stock} pcs
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    {salesSnapshot && (
                        <SectionCard
                            title="Penjualan Produk"
                            subtitle="Pcs terjual per produk dari semua toko"
                        >
                            <SalesSnapshotBody snapshot={salesSnapshot} />
                        </SectionCard>
                    )}

                    <SectionCard title="Sering Dikemas">
                        {topUnitMovers.length === 0 ? (
                            <p className="py-4 text-xs text-text-muted">
                                Belum ada pergerakan barang keluar.
                            </p>
                        ) : (
                            <div className="space-y-2">
                                {topUnitMovers.map((m) => (
                                    <div
                                        key={m.sku}
                                        className="flex items-center justify-between rounded-xl bg-surface-muted/60 px-3 py-2 text-xs"
                                    >
                                        <span className="truncate pr-2 font-semibold text-text-primary">
                                            {m.product_name} ({m.sku})
                                        </span>
                                        <span className="shrink-0 tabular-nums font-semibold whitespace-nowrap text-navy">
                                            {m.qty} pcs keluar
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>
            </div>
        </>
    );
}
