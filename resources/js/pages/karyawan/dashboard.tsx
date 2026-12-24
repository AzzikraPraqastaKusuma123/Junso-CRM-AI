import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    CalendarDays,
    ClipboardCheck,
    ExternalLink,
    MessageSquare,
    Package,
    Plus,
    Truck,
    Upload,
} from "lucide-react";
import { useState } from "react";
import { DailyBriefingCard } from "@/components/daily-briefing-card";
import {
    DashboardKpiStrip,
    DashboardWorkspaceTabs,
} from "@/components/dashboard-chrome";
import type { WorkspaceTabItem } from "@/components/dashboard-chrome";
import { DataReminders } from "@/components/data-reminders";
import { SalesSnapshotBody } from "@/components/sales-snapshot";
import type { SalesSnapshot } from "@/components/sales-snapshot";
import { LiveMonitorCard } from "@/components/live-monitor";
import type { LiveMonitorData } from "@/components/live-monitor";
import { TikTokAffiliateCard } from "@/components/tiktok-affiliate-card";
import type { TikTokAffiliateDashboardData } from "@/components/tiktok-affiliate-card";
import { MetaCommandCard } from "@/components/meta-command-card";
import type { MetaSuiteDashboardData } from "@/components/meta-command-card";
import {
    btn,
    PageHeader,
    RoleOnboardingChecklist,
    SectionCard,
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
    tiktokAffiliate?: TikTokAffiliateDashboardData;
    metaSuite?: MetaSuiteDashboardData;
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
        tiktokAffiliate,
        metaSuite,
    } = usePage<KaryawanDashboardProps>().props;
    const [shippingOrderId, setShippingOrderId] = useState<number | null>(null);
    const [workspaceTab, setWorkspaceTab] = useState<
        "work" | "live" | "tiktok" | "meta"
    >("work");

    const workspaceTabs: WorkspaceTabItem<
        "work" | "live" | "tiktok" | "meta"
    >[] = [
        {
            key: "work",
            label: "Kerja Hari Ini",
            badge:
                opsKpis.tasks_active + opsKpis.ready_to_ship > 0
                    ? opsKpis.tasks_active + opsKpis.ready_to_ship
                    : null,
        },
        ...(liveMonitor
            ? [
                  {
                      key: "live" as const,
                      label: "LIVE dan Konten",
                      statusDot:
                          liveMonitor.now.length > 0
                              ? ("live" as const)
                              : undefined,
                      badge: liveMonitor.now.length > 0 ? "LIVE" : null,
                  },
              ]
            : []),
        ...(tiktokAffiliate
            ? [
                  {
                      key: "tiktok" as const,
                      label: "TikTok Shop",
                      statusDot: tiktokAffiliate.connected
                          ? ("connected" as const)
                          : undefined,
                  },
              ]
            : []),
        ...(metaSuite
            ? [
                  {
                      key: "meta" as const,
                      label: "Meta",
                      statusDot: metaSuite.connected
                          ? ("connected" as const)
                          : undefined,
                  },
              ]
            : []),
    ];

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

            <div className="space-y-4 sm:space-y-6">
                <RoleOnboardingChecklist role="karyawan" />
                <PageHeader
                    title={`Halo, ${(auth.user?.name ?? "").split(" ")[0] || "Tim"}`}
                    description="Pesanan yang perlu dikemas, tugas dari Owner, dan stok yang perlu dicek."
                    actions={
                        <>
                            <Link
                                href="/orders?open=manual"
                                className={btn.primary}
                            >
                                <Plus className="h-4 w-4" />
                                Catat Pesanan
                            </Link>
                            <Link
                                href="/orders?channel=offline_event"
                                className={btn.secondary}
                            >
                                <CalendarDays className="h-4 w-4" />
                                Acara Offline
                            </Link>
                            <Link
                                href="/orders?open=import"
                                className={btn.secondary}
                            >
                                <Upload className="h-4 w-4" />
                                Impor Excel
                            </Link>
                            <Link
                                href="/inventory?open=import"
                                className={btn.secondary}
                            >
                                <Package className="h-4 w-4" />
                                Stok Gudang
                            </Link>
                            <Link href="/tasks" className={btn.secondary}>
                                <ClipboardCheck className="h-4 w-4" />
                                NOT
                            </Link>
                        </>
                    }
                />

                {/* 4 KPI Operasional — Strip Monokrom Presisi */}
                <DashboardKpiStrip
                    ariaLabel="Ringkasan operasional"
                    items={[
                        {
                            key: "tasks",
                            label: "Tugas aktif saya",
                            value: opsKpis.tasks_active.toLocaleString("id-ID"),
                            hint: `${opsKpis.tasks_submitted} menunggu dicek · ${opsKpis.tasks_completed} selesai`,
                            href: "/tasks",
                        },
                        {
                            key: "ready",
                            label: "Paket siap dikemas",
                            value: opsKpis.ready_to_ship.toLocaleString(
                                "id-ID",
                            ),
                            hint: `${opsKpis.new_orders_today} pesanan baru hari ini`,
                            href: "/orders?status=ready_to_ship",
                            tone:
                                opsKpis.ready_to_ship > 0
                                    ? "warning"
                                    : "default",
                        },
                        {
                            key: "low_stock",
                            label: "Stok hampir habis",
                            value: opsKpis.low_stock_count.toLocaleString(
                                "id-ID",
                            ),
                            hint: "Perlu cek fisik di rak gudang",
                            href: "/inventory?filter=low_stock",
                            tone:
                                opsKpis.low_stock_count > 0
                                    ? "danger"
                                    : "default",
                        },
                        {
                            key: "customers",
                            label: "Data pelanggan",
                            value: opsKpis.total_customers.toLocaleString(
                                "id-ID",
                            ),
                            hint: "Untuk layanan tanya jawab WA",
                            href: "/customers",
                        },
                    ]}
                />

                {/* Navigasi Ruang Kerja Beranda Staf */}
                <DashboardWorkspaceTabs
                    tabs={workspaceTabs}
                    value={workspaceTab}
                    onChange={setWorkspaceTab}
                    ariaLabel="Ruang kerja Beranda Staf"
                />

                {workspaceTab === "live" && liveMonitor && (
                    <LiveMonitorCard initial={liveMonitor} />
                )}

                {workspaceTab === "tiktok" && tiktokAffiliate && (
                    <TikTokAffiliateCard
                        data={tiktokAffiliate}
                        canManage={false}
                        showNotShortcut={true}
                        showChannelsShortcut={false}
                        defaultExpanded={true}
                    />
                )}

                {workspaceTab === "meta" && metaSuite && (
                    <MetaCommandCard
                        data={metaSuite}
                        canManageSettings={false}
                        canManageCapi={false}
                        canToggleCampaign={false}
                        defaultExpanded={true}
                    />
                )}

                {workspaceTab === "work" && (
                    <div className="space-y-4 sm:space-y-6">
                        {/* Ringkasan Jumlah Order dan Kemas Per Toko */}
                        {channelOpsSummary.length > 0 && (
                            <div className="grid grid-cols-1 divide-y divide-border-subtle overflow-hidden rounded-[10px] border border-border-subtle bg-surface sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                                {channelOpsSummary.map((ch) => (
                                    <Link
                                        key={ch.code}
                                        href={`/orders?channel=${ch.code}`}
                                        className="flex min-h-[64px] items-center justify-between gap-3 px-4 py-3.5 transition-colors duration-150 hover:bg-surface-muted/60 sm:px-5"
                                    >
                                        <div className="min-w-0">
                                            <p className="flex items-center gap-2 text-[14.5px] font-medium text-text-primary sm:text-[14px]">
                                                <span
                                                    className="h-2 w-2 shrink-0 rounded-full"
                                                    style={{
                                                        backgroundColor:
                                                            channelColorHex(
                                                                ch.code,
                                                            ),
                                                    }}
                                                />
                                                {ch.label}
                                            </p>
                                            <p className="mt-0.5 text-[12.5px] text-text-muted tabular-nums sm:text-[12px]">
                                                {ch.orders_count} pesanan ·{" "}
                                                {ch.units_count} pcs
                                            </p>
                                        </div>
                                        <div className="shrink-0 text-right">
                                            <p
                                                className={`text-[20px] leading-none font-semibold tabular-nums ${ch.ready_count > 0 ? "text-amber-700" : "text-text-primary"}`}
                                            >
                                                {ch.ready_count}
                                            </p>
                                            <p className="mt-1 text-[11.5px] text-text-muted">
                                                siap kemas
                                            </p>
                                        </div>
                                    </Link>
                                ))}
                            </div>
                        )}

                        {/* Pekerjaan mendesak selalu di atas agar langsung terbaca di HP tanpa menggulir laporan panjang */}
                        <div className="junso-fold-book grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-12 lg:gap-6">
                    <SectionCard
                        title="Tugas dari Owner"
                        className="lg:col-span-6"
                        action={
                            <Link
                                href="/tasks"
                                className="text-[13px] font-medium text-navy hover:underline"
                            >
                                Semua →
                            </Link>
                        }
                    >
                        {myTasks.length === 0 ? (
                            <p className="py-6 text-center text-[13px] text-text-muted">
                                Belum ada tugas.
                            </p>
                        ) : (
                            <div className="divide-y divide-border-subtle">
                                {myTasks.map((t) => (
                                    <div
                                        key={t.id}
                                        className="py-3.5 first:pt-0 last:pb-0"
                                    >
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <span className="rounded-md border border-border-subtle bg-surface-muted px-2 py-0.5 text-[11px] font-medium text-text-secondary">
                                                    {t.status_label}
                                                </span>
                                                {t.is_pinned_note && (
                                                    <span className="rounded-md border border-navy/20 bg-navy/[0.06] px-2 py-0.5 text-[11px] font-medium text-navy">
                                                        Note Penting
                                                    </span>
                                                )}
                                            </div>
                                            <span className="inline-flex items-center gap-1.5 text-[12px] font-medium text-text-muted tabular-nums">
                                                {typeof t.proof_count ===
                                                    "number" &&
                                                    t.proof_count > 0 && (
                                                        <span className="rounded-md border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[11px] font-medium text-success">
                                                            {t.proof_count}{" "}
                                                            bukti
                                                        </span>
                                                    )}
                                                <MessageSquare className="h-3.5 w-3.5 text-text-muted" />
                                                {t.messages_count}
                                            </span>
                                        </div>
                                        <div className="mt-2 flex items-start gap-2.5">
                                            <RolePersonAvatar
                                                variant="owner"
                                                avatarUrl={t.creator_avatar_url}
                                                preset={t.creator_avatar_preset}
                                                size="sm"
                                                title={`Dari ${t.creator_name}`}
                                            />
                                            <div className="min-w-0 flex-1">
                                                <p className="text-[14px] font-medium text-text-primary">
                                                    {t.title}
                                                </p>
                                                {t.description && (
                                                    <p className="mt-0.5 line-clamp-2 text-[13px] leading-relaxed text-text-secondary">
                                                        {t.description}
                                                    </p>
                                                )}
                                                <p className="mt-1 text-[12px] text-text-muted">
                                                    {t.task_date}
                                                    {t.due_time
                                                        ? ` · Batas ${t.due_time} WIB`
                                                        : ""}{" "}
                                                    · Dari {t.creator_name}
                                                </p>
                                            </div>
                                        </div>

                                        <div className="mt-3 flex flex-wrap gap-2">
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
                                                        className="inline-flex min-h-[44px] items-center rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-navy transition-colors duration-150 hover:bg-surface-muted sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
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
                                                        className="inline-flex min-h-[44px] items-center rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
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
                                                        className="inline-flex min-h-[44px] items-center rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-navy transition-colors duration-150 hover:bg-surface-muted sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
                                                    >
                                                        {t.source_label}
                                                    </Link>
                                                )}
                                            <Link
                                                href={`/tasks?task=${t.id}`}
                                                className="inline-flex min-h-[44px] items-center rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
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
                                className="text-[13px] font-medium text-navy hover:underline"
                            >
                                Semua →
                            </Link>
                        }
                    >
                        {readyQueue.length === 0 ? (
                            <p className="py-6 text-center text-[13px] text-text-muted">
                                Semua paket siap kirim sudah diproses.
                            </p>
                        ) : (
                            <div className="divide-y divide-border-subtle">
                                {readyQueue.map((order) => (
                                    <div
                                        key={order.id}
                                        className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                    >
                                        <div className="min-w-0">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <Link
                                                    href={`/orders/${order.id}`}
                                                    className="font-mono text-[13px] font-semibold text-navy hover:underline"
                                                >
                                                    {order.order_number}
                                                </Link>
                                                <span
                                                    className={`rounded-md border px-1.5 py-0.5 text-[11px] font-medium ${channelBadgeClass(order.channel_code)}`}
                                                >
                                                    {order.channel_name}
                                                </span>
                                                <span
                                                    className={`rounded-md border px-1.5 py-0.5 text-[11px] font-medium ${statusBadgeClass(order.status_unified)}`}
                                                >
                                                    {order.status_label}
                                                </span>
                                            </div>
                                            <p className="mt-1 text-[12.5px] text-text-muted">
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
                                                        className="inline-flex min-h-[44px] shrink-0 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-navy transition-colors duration-150 hover:bg-surface-muted sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
                                                    >
                                                        <ExternalLink className="h-3.5 w-3.5" />
                                                        Kirim di Web
                                                    </a>
                                                ) : (
                                                    <Link
                                                        href={`/orders/${order.id}`}
                                                        className="inline-flex min-h-[44px] shrink-0 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[13.5px] font-medium text-text-primary transition-colors duration-150 hover:bg-surface-muted sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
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
                                                    className="inline-flex min-h-[44px] shrink-0 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover disabled:opacity-60 sm:min-h-0 sm:h-8 sm:px-3 sm:text-[12.5px]"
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
                    className={`grid grid-cols-1 items-start gap-4 sm:gap-5 lg:gap-6 ${salesSnapshot ? "lg:grid-cols-3" : "lg:grid-cols-2"}`}
                >
                    <SectionCard
                        title="Stok Hampir Habis"
                        action={
                            <Link
                                href="/inventory"
                                className="text-[13px] font-medium text-navy hover:underline"
                            >
                                Stok Gudang →
                            </Link>
                        }
                    >
                        {lowStockItems.length === 0 ? (
                            <p className="py-4 text-[13px] text-text-muted">
                                Semua stok aman.
                            </p>
                        ) : (
                            <div className="divide-y divide-border-subtle">
                                {lowStockItems.map((item) => (
                                    <div
                                        key={item.id}
                                        className="flex items-start justify-between gap-3 py-3 text-[14px] first:pt-0 last:pb-0 sm:py-2.5 sm:text-[13px]"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="line-clamp-2 font-medium text-text-primary">
                                                {item.name}
                                            </p>
                                            <p className="mt-0.5 font-mono text-[12px] text-text-muted">
                                                {item.sku}
                                            </p>
                                        </div>
                                        <span className="shrink-0 font-semibold whitespace-nowrap text-danger tabular-nums">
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
                            <p className="py-4 text-[13px] text-text-muted">
                                Belum ada pergerakan barang keluar.
                            </p>
                        ) : (
                            <div className="divide-y divide-border-subtle">
                                {topUnitMovers.map((m) => (
                                    <div
                                        key={m.sku}
                                        className="flex items-start justify-between gap-3 py-3 text-[14px] first:pt-0 last:pb-0 sm:py-2.5 sm:text-[13px]"
                                    >
                                        <div className="min-w-0 flex-1">
                                            <p className="line-clamp-2 font-medium text-text-primary">
                                                {m.product_name}
                                            </p>
                                            <p className="mt-0.5 font-mono text-[12px] text-text-muted">
                                                {m.sku}
                                            </p>
                                        </div>
                                        <span className="shrink-0 font-semibold whitespace-nowrap text-navy tabular-nums">
                                            {m.qty} pcs keluar
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>

                        <DailyBriefingCard role="karyawan" />
                        <DataReminders />

                        {webOpsOverview && (
                            <SectionCard
                                title="Katalog dan Stok Website junso.id"
                                subtitle={`${webOpsOverview.products} produk · ${webOpsOverview.web_stock_total.toLocaleString("id-ID")} pcs stok web · ${webOpsOverview.customers_count} pelanggan (${webOpsOverview.active_members} VIP)`}
                                action={
                                    <Link
                                        href="/inventory"
                                        className="text-[13px] font-medium text-navy hover:underline"
                                    >
                                        Kelola Stok →
                                    </Link>
                                }
                            >
                                {webOpsOverview.products_breakdown.length >
                                    0 && (
                                    <div className="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border-subtle bg-border-subtle lg:grid-cols-4">
                                        {webOpsOverview.products_breakdown.map(
                                            (item) => (
                                                <Link
                                                    key={item.id}
                                                    href={`/inventory?search=${encodeURIComponent(item.sku)}`}
                                                    className="bg-surface p-3.5 transition-colors duration-150 hover:bg-surface-muted/60"
                                                >
                                                    <div className="flex items-center justify-between gap-1">
                                                        <span className="font-mono text-[11px] font-medium text-navy">
                                                            {item.sku}
                                                        </span>
                                                        <span className="text-[11px] text-text-muted tabular-nums">
                                                            Web:{" "}
                                                            {item.web_stock}
                                                        </span>
                                                    </div>
                                                    <p className="mt-1 truncate text-[13px] font-medium text-text-primary">
                                                        {item.name}
                                                    </p>
                                                    <p className="mt-0.5 text-[12px] text-text-muted tabular-nums">
                                                        Gudang:{" "}
                                                        <strong className="font-semibold text-text-primary">
                                                            {
                                                                item.warehouse_stock
                                                            }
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
                    </div>
                )}
            </div>
        </>
    );
}
