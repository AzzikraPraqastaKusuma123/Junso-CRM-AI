import { Head, Link, router, usePage } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowRight,
    CalendarClock,
    CalendarDays,
    CheckCircle2,
    Clapperboard,
    ClipboardCheck,
    ExternalLink,
    MessageSquare,
    MessagesSquare,
    Package,
    Plus,
    Radio,
    ShieldCheck,
    Sparkles,
    Truck,
    Upload,
    Users,
} from "lucide-react";
import { useMemo, useState } from "react";
import { AttendanceQuickCard } from "@/components/attendance/quick-card";
import { DailyBriefingCard } from "@/components/daily-briefing-card";
import {
    DashboardActionStrip,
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

type OrderQueueRow = {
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
};

type QcSummaryData = {
    open_packages: number;
    held_packages: number;
    passed_today: number;
    open_complaints: number;
    recent_packages: Array<{
        id: number;
        internal_code: string;
        order_ref: string | null;
        source: string | null;
        status: string;
        hold_reason: string | null;
        entered_at: string | null;
    }>;
};

type TodayScheduleData = {
    total_count: number;
    live_items: Array<{
        id: string;
        date: string;
        time_label: string;
        title: string;
        person: string;
        platform: string;
        status: string;
        href: string;
    }>;
    content_items: Array<{
        id: number;
        date: string;
        time_label: string;
        title: string;
        person: string;
        platforms: string[];
        status: string;
        approval_status: string | null;
        href: string;
    }>;
    upload_items: Array<{
        id: number;
        date: string;
        time_label: string;
        title: string;
        platform: string;
        status: string;
        href: string;
    }>;
};

type UnreadInboxData = {
    total_unread: number;
    not_unread: number;
    web_chat_unread: number;
    not_rooms: Array<{
        id: number;
        title: string;
        room_kind: string;
        unread_count: number;
        sender_name: string | null;
        preview: string;
        last_message_at: string | null;
        href: string;
    }>;
    web_chats: Array<{
        id: number;
        visitor_name: string;
        unread_for_admin: number;
        needs_admin: boolean;
        mode: string;
        preview: string;
        last_message_at: string | null;
        href: string;
    }>;
};

type MarketingRadarData = {
    affiliate_due_followup: number;
    affiliate_contacted_7d: number;
    affiliate_new_submissions: number;
    ai_jobs_attention: number;
    ai_jobs_running: number;
    recent_ai_jobs: Array<{
        id: number;
        product_name: string;
        status: string;
        mode: string | null;
        status_message: string | null;
        updated_at: string | null;
        href: string;
    }>;
};

type KaryawanDashboardProps = SharedProps & {
    opsKpis: {
        ready_to_ship: number;
        new_orders_today: number;
        tasks_active: number;
        tasks_submitted: number;
        tasks_completed: number;
        low_stock_count: number;
        total_customers: number;
        unread_chats?: number;
        today_schedule_count?: number;
        qc_open_count?: number;
        marketing_attention_count?: number;
    };
    myTasks: DailyTaskPreview[];
    readyQueue: OrderQueueRow[];
    recentOrders?: OrderQueueRow[];
    qcSummary?: QcSummaryData;
    todaySchedule?: TodayScheduleData;
    unreadInbox?: UnreadInboxData;
    marketingRadar?: MarketingRadarData;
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

function isDuplicateText(title: string, desc?: string | null): boolean {
    if (!desc) return true;
    const a = title.trim().toLowerCase();
    const b = desc.trim().toLowerCase();
    return b === "" || b === a || b.startsWith(a);
}

function qcStatusBadge(status: string): { label: string; cls: string } {
    switch (status) {
        case "tahan_qc":
            return {
                label: "Tahan QC",
                cls: "border-rose-200 bg-rose-50 text-danger",
            };
        case "dipacking":
            return {
                label: "Dipacking",
                cls: "border-amber-200 bg-amber-50 text-amber-800",
            };
        case "lolos_qc":
            return {
                label: "Lolos QC",
                cls: "border-emerald-200 bg-emerald-50 text-success",
            };
        case "diserahkan":
            return {
                label: "Diserahkan",
                cls: "border-border-subtle bg-surface-muted text-text-secondary",
            };
        default:
            return {
                label: "Baru",
                cls: "border-navy/20 bg-indigo-50 text-navy",
            };
    }
}

function aiJobBadge(status: string): { label: string; cls: string } {
    switch (status) {
        case "needs_review":
            return {
                label: "Perlu Cek",
                cls: "border-amber-200 bg-amber-50 text-amber-900",
            };
        case "failed":
            return {
                label: "Gagal",
                cls: "border-rose-200 bg-rose-50 text-danger",
            };
        case "running":
            return {
                label: "Berjalan",
                cls: "border-navy/20 bg-indigo-50 text-navy",
            };
        case "sent":
            return {
                label: "Terkirim",
                cls: "border-emerald-200 bg-emerald-50 text-success",
            };
        default:
            return {
                label: status,
                cls: "border-border-subtle bg-surface-muted text-text-secondary",
            };
    }
}

function formatShortDateId(ymd: string): string {
    try {
        return new Date(`${ymd}T12:00:00Z`).toLocaleDateString("id-ID", {
            day: "numeric",
            month: "short",
            timeZone: "UTC",
        });
    } catch {
        return ymd;
    }
}

function formatShortClockWib(iso: string | null): string {
    if (!iso) return "";
    try {
        return new Date(iso)
            .toLocaleTimeString("id-ID", {
                hour: "2-digit",
                minute: "2-digit",
                timeZone: "Asia/Jakarta",
            })
            .replace(".", ":");
    } catch {
        return "";
    }
}

export default function KaryawanDashboard() {
    const {
        auth,
        opsKpis,
        channelOpsSummary = [],
        webOpsOverview,
        myTasks,
        readyQueue,
        recentOrders = [],
        qcSummary,
        todaySchedule,
        unreadInbox,
        marketingRadar,
        lowStockItems,
        topUnitMovers,
        salesSnapshot,
        liveMonitor,
        tiktokAffiliate,
        metaSuite,
    } = usePage<KaryawanDashboardProps>().props;

    const [shippingOrderId, setShippingOrderId] = useState<number | null>(null);
    const [taskBusyId, setTaskBusyId] = useState<number | null>(null);
    const [workspaceTab, setWorkspaceTab] = useState<
        "work" | "live" | "tiktok" | "meta"
    >("work");
    const [taskFilter, setTaskFilter] = useState<"all" | "active" | "submitted">(
        "all",
    );
    const [orderPanelTab, setOrderPanelTab] = useState<
        "ready" | "recent" | "qc"
    >(readyQueue.length > 0 ? "ready" : recentOrders.length > 0 ? "recent" : "ready");
    const [scheduleTab, setScheduleTab] = useState<
        "live" | "content" | "upload"
    >(() => {
        if ((todaySchedule?.live_items.length ?? 0) > 0) return "live";
        if ((todaySchedule?.content_items.length ?? 0) > 0) return "content";
        if ((todaySchedule?.upload_items.length ?? 0) > 0) return "upload";
        return "live";
    });
    const [inboxTab, setInboxTab] = useState<"not" | "web">(() =>
        (unreadInbox?.web_chat_unread ?? 0) > 0 &&
        (unreadInbox?.not_unread ?? 0) === 0
            ? "web"
            : "not",
    );
    const [productTab, setProductTab] = useState<"sales" | "packed">(
        salesSnapshot ? "sales" : "packed",
    );
    const [webStockFilter, setWebStockFilter] = useState<
        "all" | "diff" | "empty"
    >("all");

    const filteredTasks = useMemo(() => {
        if (taskFilter === "active") {
            return myTasks.filter((t) =>
                ["pending", "in_progress", "revision"].includes(t.status),
            );
        }
        if (taskFilter === "submitted") {
            return myTasks.filter((t) => t.status === "submitted");
        }
        return myTasks;
    }, [myTasks, taskFilter]);

    const webProducts = webOpsOverview?.products_breakdown ?? [];
    const webDiffCount = useMemo(
        () =>
            webProducts.filter((p) => p.web_stock !== p.warehouse_stock).length,
        [webProducts],
    );
    const webEmptyCount = useMemo(
        () =>
            webProducts.filter(
                (p) => p.web_stock <= 0 || p.warehouse_stock <= 0,
            ).length,
        [webProducts],
    );
    const filteredWebProducts = useMemo(() => {
        if (webStockFilter === "diff") {
            return webProducts.filter((p) => p.web_stock !== p.warehouse_stock);
        }
        if (webStockFilter === "empty") {
            return webProducts.filter(
                (p) => p.web_stock <= 0 || p.warehouse_stock <= 0,
            );
        }
        return webProducts;
    }, [webProducts, webStockFilter]);

    const maxPackedQty = useMemo(
        () => Math.max(1, ...topUnitMovers.map((m) => m.qty)),
        [topUnitMovers],
    );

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

    const pillBtn = (active: boolean) =>
        `inline-flex shrink-0 items-center gap-1 rounded-md px-2.5 py-1 text-[11.5px] font-medium transition-colors duration-150 ${
            active
                ? "bg-navy text-white"
                : "text-text-secondary hover:bg-surface-muted hover:text-text-primary"
        }`;

    return (
        <>
            <Head title="Kerja Hari Ini (Staf)" />

            <div className="space-y-4 sm:space-y-5">
                <RoleOnboardingChecklist role="karyawan" />
                <PageHeader
                    title={`Halo, ${(auth.user?.name ?? "").split(" ")[0] || "Tim"}`}
                    description="Pesanan lintas toko, tugas NOT, jadwal LIVE dan konten, serta stok gudang hari ini."
                    actions={
                        <div className="flex flex-wrap items-center gap-1.5 sm:gap-2">
                            <Link
                                href="/orders?open=manual"
                                className={btn.primary}
                            >
                                <Plus className="h-4 w-4" />
                                <span>Catat Pesanan</span>
                            </Link>
                            <Link
                                href="/orders?channel=offline_event"
                                className={btn.secondary}
                            >
                                <CalendarDays className="h-4 w-4" />
                                <span>Acara Offline</span>
                            </Link>
                            <Link
                                href="/orders?open=import"
                                className={btn.secondary}
                            >
                                <Upload className="h-4 w-4" />
                                <span className="hidden min-[400px]:inline">
                                    Impor Excel
                                </span>
                                <span className="min-[400px]:hidden">Impor</span>
                            </Link>
                            <Link
                                href="/inventory?open=import"
                                className={btn.secondary}
                            >
                                <Package className="h-4 w-4" />
                                <span>Stok Gudang</span>
                            </Link>
                            <Link href="/tasks" className={btn.secondary}>
                                <ClipboardCheck className="h-4 w-4" />
                                <span>NOT</span>
                            </Link>
                        </div>
                    }
                />
                <AttendanceQuickCard />

                {/* 4 KPI Operasional Utama */}
                <DashboardKpiStrip
                    ariaLabel="Ringkasan operasional"
                    items={[
                        {
                            key: "tasks",
                            label: "Tugas NOT aktif",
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

                {/* Fokus Kerja Cepat Harian (tanpa duplikasi KPI di atas) */}
                <DashboardActionStrip
                    ariaLabel="Fokus kerja karyawan hari ini"
                    items={[
                        {
                            href: "/tasks",
                            label: "Pesan belum dibaca",
                            value:
                                unreadInbox?.total_unread ??
                                opsKpis.unread_chats ??
                                0,
                            unit: "pesan",
                        },
                        {
                            href: "/tasks?mode=live",
                            label: "Agenda hari ini",
                            value:
                                todaySchedule?.total_count ??
                                opsKpis.today_schedule_count ??
                                0,
                            unit: "jadwal",
                        },
                        {
                            href: "/agen/qc",
                            label: "QC dan komplain aktif",
                            value:
                                qcSummary?.open_packages ??
                                opsKpis.qc_open_count ??
                                0,
                            unit: "paket",
                            tone:
                                (qcSummary?.open_packages ??
                                    opsKpis.qc_open_count ??
                                    0) > 0
                                    ? "danger"
                                    : "default",
                        },
                        {
                            href: "/affiliates",
                            label: "Follow-up dan AI Konten",
                            value: opsKpis.marketing_attention_count ?? 0,
                            unit: "perlu cek",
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
                    <div className="space-y-4 sm:space-y-5">
                        {/* Baris 4 Kanal Sejajar (2x2 di HP/Tablet, 4 Kolom penuh di Desktop tanpa slot kosong) */}
                        {channelOpsSummary.length > 0 && (
                            <div className="junso-kpi-grid grid grid-cols-2 gap-px overflow-hidden rounded-[10px] border border-border-subtle bg-border-subtle lg:grid-cols-4">
                                {channelOpsSummary.map((ch) => (
                                    <Link
                                        key={ch.code}
                                        href={`/orders?channel=${ch.code}`}
                                        className="flex min-h-[68px] flex-col justify-between gap-2 bg-surface px-3.5 py-3 transition-colors duration-150 hover:bg-surface-muted/60 sm:flex-row sm:items-center sm:px-4 sm:py-3.5"
                                    >
                                        <div className="min-w-0">
                                            <p className="flex items-center gap-2 text-[13.5px] font-medium text-text-primary sm:text-[14px]">
                                                <span
                                                    className="h-2 w-2 shrink-0 rounded-full"
                                                    style={{
                                                        backgroundColor:
                                                            channelColorHex(
                                                                ch.code,
                                                            ),
                                                    }}
                                                />
                                                <span className="truncate">
                                                    {ch.label}
                                                </span>
                                            </p>
                                            <p className="mt-0.5 text-[12px] text-text-muted tabular-nums">
                                                {ch.orders_count} pesanan ·{" "}
                                                {ch.units_count} pcs
                                            </p>
                                        </div>
                                        <div className="flex items-baseline gap-1.5 sm:shrink-0 sm:flex-col sm:items-end sm:gap-0 sm:text-right">
                                            <p
                                                className={`text-[18px] leading-none font-semibold tabular-nums sm:text-[20px] ${ch.ready_count > 0 ? "text-amber-700" : "text-text-primary"}`}
                                            >
                                                {ch.ready_count}
                                            </p>
                                            <p className="text-[11px] text-text-muted sm:mt-1">
                                                siap kemas
                                            </p>
                                        </div>
                                    </Link>
                                ))}
                            </div>
                        )}

                        {/* Workspace Inti 2 Kolom Seimbang (Tanpa Ruang Mati di Sisi Kanan) */}
                        <div className="junso-fold-book grid grid-cols-1 items-start gap-4 sm:gap-5 lg:grid-cols-12">
                            {/* KOLOM KIRI: Tugas NOT + Pesan & Chat Cepat */}
                            <div className="flex min-w-0 flex-col gap-4 sm:gap-5 lg:col-span-6">
                                <SectionCard
                                    title="Tugas NOT"
                                    action={
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <div className="no-scrollbar inline-flex max-w-full items-center overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted/70 p-0.5">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setTaskFilter("all")
                                                    }
                                                    className={pillBtn(
                                                        taskFilter === "all",
                                                    )}
                                                >
                                                    Semua
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setTaskFilter("active")
                                                    }
                                                    className={pillBtn(
                                                        taskFilter === "active",
                                                    )}
                                                >
                                                    Aktif
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setTaskFilter(
                                                            "submitted",
                                                        )
                                                    }
                                                    className={pillBtn(
                                                        taskFilter ===
                                                            "submitted",
                                                    )}
                                                >
                                                    Cek
                                                </button>
                                            </div>
                                            <Link
                                                href="/tasks"
                                                className="text-[12.5px] font-medium text-navy hover:underline"
                                            >
                                                Semua →
                                            </Link>
                                        </div>
                                    }
                                >
                                    {filteredTasks.length === 0 ? (
                                        <div className="flex flex-col items-center justify-center py-6 text-center">
                                            <CheckCircle2 className="h-6 w-6 text-success/75" />
                                            <p className="mt-2 text-[13px] font-medium text-text-primary">
                                                {taskFilter === "all"
                                                    ? "Belum ada tugas NOT aktif."
                                                    : "Tidak ada tugas pada filter ini."}
                                            </p>
                                            <Link
                                                href="/tasks"
                                                className="mt-2 inline-flex items-center gap-1 text-[12.5px] font-medium text-navy hover:underline"
                                            >
                                                Buka halaman NOT{" "}
                                                <ArrowRight className="h-3.5 w-3.5" />
                                            </Link>
                                        </div>
                                    ) : (
                                        <div className="divide-y divide-border-subtle">
                                            {filteredTasks.map((t) => {
                                                const showDesc =
                                                    !isDuplicateText(
                                                        t.title,
                                                        t.description,
                                                    );
                                                return (
                                                    <div
                                                        key={t.id}
                                                        className="py-3 first:pt-0 last:pb-0"
                                                    >
                                                        <div className="flex items-start gap-2.5">
                                                            <RolePersonAvatar
                                                                variant="owner"
                                                                avatarUrl={
                                                                    t.creator_avatar_url
                                                                }
                                                                preset={
                                                                    t.creator_avatar_preset
                                                                }
                                                                size="sm"
                                                                title={`Dari ${t.creator_name}`}
                                                            />
                                                            <div className="min-w-0 flex-1">
                                                                <div className="flex flex-wrap items-center justify-between gap-1.5">
                                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                                        <span className="rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[11px] font-medium text-text-secondary">
                                                                            {
                                                                                t.status_label
                                                                            }
                                                                        </span>
                                                                        {t.is_overdue && (
                                                                            <span className="rounded border border-rose-200 bg-rose-50 px-1.5 py-0.5 text-[11px] font-medium text-danger">
                                                                                Terlambat
                                                                            </span>
                                                                        )}
                                                                        {t.is_pinned_note && (
                                                                            <span className="rounded border border-navy/20 bg-navy/[0.06] px-1.5 py-0.5 text-[11px] font-medium text-navy">
                                                                                Note
                                                                                Penting
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                    <span className="inline-flex items-center gap-1.5 text-[11.5px] font-medium text-text-muted tabular-nums">
                                                                        {typeof t.proof_count ===
                                                                            "number" &&
                                                                            t.proof_count >
                                                                                0 && (
                                                                                <span className="rounded border border-emerald-200 bg-emerald-50 px-1.5 py-0.5 text-[10.5px] font-medium text-success">
                                                                                    {
                                                                                        t.proof_count
                                                                                    }{" "}
                                                                                    bukti
                                                                                </span>
                                                                            )}
                                                                        <MessageSquare className="h-3.5 w-3.5 text-text-muted" />
                                                                        {
                                                                            t.messages_count
                                                                        }
                                                                    </span>
                                                                </div>
                                                                <Link
                                                                    href={`/tasks?task=${t.id}`}
                                                                    className="mt-1 block line-clamp-2 text-[13.5px] leading-snug font-medium text-text-primary hover:text-navy"
                                                                >
                                                                    {t.title}
                                                                </Link>
                                                                {showDesc && (
                                                                    <p className="mt-0.5 line-clamp-1 text-[12.5px] text-text-secondary">
                                                                        {
                                                                            t.description
                                                                        }
                                                                    </p>
                                                                )}
                                                                <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
                                                                    <p className="text-[11.5px] text-text-muted">
                                                                        {formatShortDateId(
                                                                            t.task_date,
                                                                        )}
                                                                        {t.due_time
                                                                            ? ` · ${t.due_time} WIB`
                                                                            : ""}{" "}
                                                                        · Dari{" "}
                                                                        {
                                                                            t.creator_name
                                                                        }
                                                                    </p>
                                                                    <div className="flex flex-wrap items-center gap-1.5">
                                                                        {t.status !==
                                                                            "in_progress" &&
                                                                            t.status !==
                                                                                "completed" && (
                                                                                <button
                                                                                    type="button"
                                                                                    disabled={taskBusyId === t.id}
                                                                                    onClick={() =>
                                                                                        router.patch(
                                                                                            `/tasks/${t.id}/status`,
                                                                                            {
                                                                                                status: "in_progress",
                                                                                            },
                                                                                            {
                                                                                                preserveScroll: true,
                                                                                                onStart: () => setTaskBusyId(t.id),
                                                                                                onFinish: () => setTaskBusyId(null),
                                                                                            },
                                                                                        )
                                                                                    }
                                                                                    className="inline-flex min-h-[40px] items-center rounded-md border border-border-subtle bg-surface px-3 text-[12px] font-medium text-navy transition-colors hover:bg-surface-muted disabled:opacity-50 sm:min-h-0 sm:h-7 sm:px-2.5"
                                                                                >
                                                                                    {taskBusyId === t.id ? "..." : "Kerjakan"}
                                                                                </button>
                                                                            )}
                                                                        {t.status !==
                                                                            "submitted" &&
                                                                            t.status !==
                                                                                "completed" && (
                                                                                <button
                                                                                    type="button"
                                                                                    disabled={taskBusyId === t.id}
                                                                                    onClick={() =>
                                                                                        router.patch(
                                                                                            `/tasks/${t.id}/status`,
                                                                                            {
                                                                                                status: "submitted",
                                                                                            },
                                                                                            {
                                                                                                preserveScroll: true,
                                                                                                onStart: () => setTaskBusyId(t.id),
                                                                                                onFinish: () => setTaskBusyId(null),
                                                                                            },
                                                                                        )
                                                                                    }
                                                                                    className="inline-flex min-h-[40px] items-center rounded-md bg-navy px-3 text-[12px] font-medium text-white transition-colors hover:bg-navy-hover disabled:opacity-50 sm:min-h-0 sm:h-7 sm:px-2.5"
                                                                                >
                                                                                    {taskBusyId === t.id ? "..." : "Selesai"}
                                                                                </button>
                                                                            )}
                                                                        {isStaffNavigablePath(
                                                                            t.source_path,
                                                                        ) &&
                                                                            t.source_path &&
                                                                            t.source_label && (
                                                                                <Link
                                                                                    href={
                                                                                        t.source_path
                                                                                    }
                                                                                    className="inline-flex min-h-[40px] items-center rounded-md border border-border-subtle bg-surface px-3 text-[12px] font-medium text-navy transition-colors hover:bg-surface-muted sm:min-h-0 sm:h-7 sm:px-2.5"
                                                                                >
                                                                                    {
                                                                                        t.source_label
                                                                                    }
                                                                                </Link>
                                                                            )}
                                                                        <Link
                                                                            href={`/tasks?task=${t.id}`}
                                                                            className="inline-flex h-8 items-center rounded-md border border-border-subtle bg-surface px-2.5 text-[12px] font-medium text-text-primary transition-colors hover:bg-surface-muted sm:h-7"
                                                                        >
                                                                            Balas
                                                                        </Link>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    )}
                                </SectionCard>

                                {/* KARTU BARU: Pesan & Chat Cepat (Grup NOT, Chat Personal, dan Chat Website) */}
                                {unreadInbox && (
                                    <SectionCard
                                        title="Pesan dan Chat Cepat"
                                        action={
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <div className="no-scrollbar inline-flex max-w-full items-center overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted/70 p-0.5">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setInboxTab("not")
                                                        }
                                                        className={pillBtn(
                                                            inboxTab === "not",
                                                        )}
                                                    >
                                                        <span>Ruang NOT</span>
                                                        {unreadInbox.not_unread >
                                                            0 && (
                                                            <span
                                                                className={`rounded-full px-1.5 text-[10.5px] font-semibold tabular-nums ${
                                                                    inboxTab ===
                                                                    "not"
                                                                        ? "bg-white/20 text-white"
                                                                        : "bg-navy/10 text-navy"
                                                                }`}
                                                            >
                                                                {
                                                                    unreadInbox.not_unread
                                                                }
                                                            </span>
                                                        )}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setInboxTab("web")
                                                        }
                                                        className={pillBtn(
                                                            inboxTab === "web",
                                                        )}
                                                    >
                                                        <span>Chat Web</span>
                                                        {unreadInbox.web_chat_unread >
                                                            0 && (
                                                            <span
                                                                className={`rounded-full px-1.5 text-[10.5px] font-semibold tabular-nums ${
                                                                    inboxTab ===
                                                                    "web"
                                                                        ? "bg-white/20 text-white"
                                                                        : "bg-amber-100 text-amber-800"
                                                                }`}
                                                            >
                                                                {
                                                                    unreadInbox.web_chat_unread
                                                                }
                                                            </span>
                                                        )}
                                                    </button>
                                                </div>
                                                <Link
                                                    href={
                                                        inboxTab === "not"
                                                            ? "/tasks"
                                                            : "/web-chat"
                                                    }
                                                    className="text-[12.5px] font-medium text-navy hover:underline"
                                                >
                                                    Buka →
                                                </Link>
                                            </div>
                                        }
                                    >
                                        {inboxTab === "not" ? (
                                            unreadInbox.not_rooms.length ===
                                            0 ? (
                                                <p className="py-4 text-center text-[13px] text-text-muted">
                                                    Belum ada ruang percakapan
                                                    aktif.
                                                </p>
                                            ) : (
                                                <div className="divide-y divide-border-subtle">
                                                    {unreadInbox.not_rooms.map(
                                                        (room) => (
                                                            <Link
                                                                key={room.id}
                                                                href={room.href}
                                                                className="flex items-start justify-between gap-3 py-2.5 transition-colors first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                            >
                                                                <div className="flex min-w-0 items-start gap-2.5">
                                                                    <span className="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border border-border-subtle bg-surface-muted text-navy">
                                                                        {room.room_kind ===
                                                                        "direct" ? (
                                                                            <MessageSquare className="h-4 w-4" />
                                                                        ) : (
                                                                            <MessagesSquare className="h-4 w-4" />
                                                                        )}
                                                                    </span>
                                                                    <div className="min-w-0">
                                                                        <p className="truncate text-[13.5px] font-medium text-text-primary">
                                                                            {
                                                                                room.title
                                                                            }
                                                                        </p>
                                                                        <p className="mt-0.5 line-clamp-1 text-[12px] text-text-muted">
                                                                            {room.sender_name
                                                                                ? `${room.sender_name}: `
                                                                                : ""}
                                                                            {
                                                                                room.preview
                                                                            }
                                                                        </p>
                                                                    </div>
                                                                </div>
                                                                <div className="flex shrink-0 flex-col items-end gap-1">
                                                                    {room.last_message_at && (
                                                                        <span className="text-[11px] text-text-muted tabular-nums">
                                                                            {formatShortClockWib(
                                                                                room.last_message_at,
                                                                            )}
                                                                        </span>
                                                                    )}
                                                                    {room.unread_count >
                                                                        0 && (
                                                                        <span className="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-navy px-1.5 text-[10.5px] font-semibold text-white tabular-nums">
                                                                            {
                                                                                room.unread_count
                                                                            }
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            </Link>
                                                        ),
                                                    )}
                                                </div>
                                            )
                                        ) : unreadInbox.web_chats.length ===
                                          0 ? (
                                            <p className="py-4 text-center text-[13px] text-text-muted">
                                                Belum ada chat pelanggan aktif
                                                dari website.
                                            </p>
                                        ) : (
                                            <div className="divide-y divide-border-subtle">
                                                {unreadInbox.web_chats.map(
                                                    (chat) => (
                                                        <Link
                                                            key={chat.id}
                                                            href={chat.href}
                                                            className="flex items-start justify-between gap-3 py-2.5 transition-colors first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                        >
                                                            <div className="min-w-0 flex-1">
                                                                <div className="flex flex-wrap items-center gap-1.5">
                                                                    <p className="truncate text-[13.5px] font-medium text-text-primary">
                                                                        {
                                                                            chat.visitor_name
                                                                        }
                                                                    </p>
                                                                    {chat.needs_admin && (
                                                                        <span className="rounded border border-amber-200 bg-amber-50 px-1.5 py-0.5 text-[10.5px] font-semibold text-amber-800">
                                                                            Butuh
                                                                            CS
                                                                        </span>
                                                                    )}
                                                                </div>
                                                                <p className="mt-0.5 line-clamp-1 text-[12px] text-text-muted">
                                                                    {
                                                                        chat.preview
                                                                    }
                                                                </p>
                                                            </div>
                                                            <div className="flex shrink-0 flex-col items-end gap-1">
                                                                {chat.last_message_at && (
                                                                    <span className="text-[11px] text-text-muted tabular-nums">
                                                                        {formatShortClockWib(
                                                                            chat.last_message_at,
                                                                        )}
                                                                    </span>
                                                                )}
                                                                {chat.unread_for_admin >
                                                                    0 && (
                                                                    <span className="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-[#F43F5E] px-1.5 text-[10.5px] font-semibold text-white tabular-nums">
                                                                        {
                                                                            chat.unread_for_admin
                                                                        }
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </Link>
                                                    ),
                                                )}
                                            </div>
                                        )}
                                    </SectionCard>
                                )}
                            </div>

                            {/* KOLOM KANAN: Antrean Pesanan & QC + Jadwal 3 Hari Ini */}
                            <div className="flex min-w-0 flex-col gap-4 sm:gap-5 lg:col-span-6">
                                <SectionCard
                                    title="Pesanan dan QC"
                                    action={
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <div className="no-scrollbar inline-flex max-w-full items-center overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted/70 p-0.5">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setOrderPanelTab(
                                                            "ready",
                                                        )
                                                    }
                                                    className={pillBtn(
                                                        orderPanelTab ===
                                                            "ready",
                                                    )}
                                                >
                                                    Siap ({readyQueue.length})
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setOrderPanelTab(
                                                            "recent",
                                                        )
                                                    }
                                                    className={pillBtn(
                                                        orderPanelTab ===
                                                            "recent",
                                                    )}
                                                >
                                                    Terbaru (
                                                    {recentOrders.length})
                                                </button>
                                                {qcSummary && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setOrderPanelTab(
                                                                "qc",
                                                            )
                                                        }
                                                        className={pillBtn(
                                                            orderPanelTab ===
                                                                "qc",
                                                        )}
                                                    >
                                                        QC (
                                                        {
                                                            qcSummary.open_packages
                                                        }
                                                        )
                                                    </button>
                                                )}
                                            </div>
                                            <Link
                                                href={
                                                    orderPanelTab === "qc"
                                                        ? "/agen/qc"
                                                        : "/orders"
                                                }
                                                className="text-[12.5px] font-medium text-navy hover:underline"
                                            >
                                                Semua →
                                            </Link>
                                        </div>
                                    }
                                >
                                    {orderPanelTab === "ready" &&
                                        (readyQueue.length === 0 ? (
                                            <div className="flex flex-col items-center justify-center py-5 text-center">
                                                <CheckCircle2 className="h-6 w-6 text-success/80" />
                                                <p className="mt-2 text-[13px] font-medium text-text-primary">
                                                    Semua paket siap kirim sudah
                                                    diproses.
                                                </p>
                                                {recentOrders.length > 0 && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setOrderPanelTab(
                                                                "recent",
                                                            )
                                                        }
                                                        className="mt-2 inline-flex items-center gap-1 text-[12.5px] font-medium text-navy hover:underline"
                                                    >
                                                        Lihat{" "}
                                                        {recentOrders.length}{" "}
                                                        pesanan terbaru lintas
                                                        toko{" "}
                                                        <ArrowRight className="h-3.5 w-3.5" />
                                                    </button>
                                                )}
                                            </div>
                                        ) : (
                                            <div className="divide-y divide-border-subtle">
                                                {readyQueue.map((order) => (
                                                    <div
                                                        key={order.id}
                                                        className="flex flex-wrap items-center justify-between gap-2.5 py-2.5 first:pt-0 last:pb-0"
                                                    >
                                                        <div className="min-w-0 flex-1">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <Link
                                                                    href={`/orders/${order.id}`}
                                                                    className="font-mono text-[13px] font-semibold text-navy hover:underline"
                                                                >
                                                                    {
                                                                        order.order_number
                                                                    }
                                                                </Link>
                                                                <span
                                                                    className={`rounded border px-1.5 py-0.5 text-[10.5px] font-medium ${channelBadgeClass(order.channel_code)}`}
                                                                >
                                                                    {
                                                                        order.channel_name
                                                                    }
                                                                </span>
                                                                <span
                                                                    className={`rounded border px-1.5 py-0.5 text-[10.5px] font-medium ${statusBadgeClass(order.status_unified)}`}
                                                                >
                                                                    {
                                                                        order.status_label
                                                                    }
                                                                </span>
                                                            </div>
                                                            <p className="mt-0.5 truncate text-[12px] text-text-muted">
                                                                {
                                                                    order.buyer_name
                                                                }{" "}
                                                                (
                                                                {order.shipping_city ||
                                                                    "—"}
                                                                ) ·{" "}
                                                                {
                                                                    order.items_count
                                                                }{" "}
                                                                pcs ·{" "}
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
                                                                        className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-md border border-border-subtle bg-surface px-2.5 text-[12px] font-medium text-navy transition-colors hover:bg-surface-muted"
                                                                    >
                                                                        <ExternalLink className="h-3.5 w-3.5" />
                                                                        Kirim di
                                                                        Web
                                                                    </a>
                                                                ) : (
                                                                    <Link
                                                                        href={`/orders/${order.id}`}
                                                                        className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-md border border-border-subtle bg-surface px-2.5 text-[12px] font-medium text-text-primary transition-colors hover:bg-surface-muted"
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
                                                                    className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-md bg-navy px-2.5 text-[12px] font-medium text-white transition-colors hover:bg-navy-hover disabled:opacity-60"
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
                                        ))}

                                    {orderPanelTab === "recent" &&
                                        (recentOrders.length === 0 ? (
                                            <p className="py-6 text-center text-[13px] text-text-muted">
                                                Belum ada pesanan tercatat.
                                            </p>
                                        ) : (
                                            <div className="divide-y divide-border-subtle">
                                                {recentOrders.map((order) => (
                                                    <Link
                                                        key={order.id}
                                                        href={`/orders/${order.id}`}
                                                        className="flex flex-wrap items-center justify-between gap-2 py-2.5 transition-colors first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                    >
                                                        <div className="min-w-0 flex-1">
                                                            <div className="flex flex-wrap items-center gap-1.5">
                                                                <span className="font-mono text-[13px] font-semibold text-navy">
                                                                    {
                                                                        order.order_number
                                                                    }
                                                                </span>
                                                                <span
                                                                    className={`rounded border px-1.5 py-0.5 text-[10.5px] font-medium ${channelBadgeClass(order.channel_code)}`}
                                                                >
                                                                    {
                                                                        order.channel_name
                                                                    }
                                                                </span>
                                                            </div>
                                                            <p className="mt-0.5 truncate text-[12px] text-text-muted">
                                                                {
                                                                    order.buyer_name
                                                                }{" "}
                                                                ·{" "}
                                                                {
                                                                    order.items_count
                                                                }{" "}
                                                                pcs ·{" "}
                                                                {formatDateTime(
                                                                    order.ordered_at,
                                                                )}
                                                            </p>
                                                        </div>
                                                        <span
                                                            className={`shrink-0 rounded border px-2 py-0.5 text-[11px] font-medium ${statusBadgeClass(order.status_unified)}`}
                                                        >
                                                            {order.status_label}
                                                        </span>
                                                    </Link>
                                                ))}
                                            </div>
                                        ))}

                                    {orderPanelTab === "qc" && qcSummary && (
                                        <div className="space-y-3">
                                            <div className="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border-subtle bg-border-subtle sm:grid-cols-4">
                                                <div className="bg-surface px-3 py-2">
                                                    <p className="text-[11px] text-text-muted">
                                                        Antre QC
                                                    </p>
                                                    <p className="mt-0.5 text-[16px] font-semibold text-text-primary tabular-nums">
                                                        {
                                                            qcSummary.open_packages
                                                        }
                                                    </p>
                                                </div>
                                                <div className="bg-surface px-3 py-2">
                                                    <p className="text-[11px] text-text-muted">
                                                        Ditahan
                                                    </p>
                                                    <p
                                                        className={`mt-0.5 text-[16px] font-semibold tabular-nums ${qcSummary.held_packages > 0 ? "text-danger" : "text-text-primary"}`}
                                                    >
                                                        {
                                                            qcSummary.held_packages
                                                        }
                                                    </p>
                                                </div>
                                                <div className="bg-surface px-3 py-2">
                                                    <p className="text-[11px] text-text-muted">
                                                        Lolos Hari Ini
                                                    </p>
                                                    <p className="mt-0.5 text-[16px] font-semibold text-success tabular-nums">
                                                        {qcSummary.passed_today}
                                                    </p>
                                                </div>
                                                <div className="bg-surface px-3 py-2">
                                                    <p className="text-[11px] text-text-muted">
                                                        Komplain Aktif
                                                    </p>
                                                    <p
                                                        className={`mt-0.5 text-[16px] font-semibold tabular-nums ${qcSummary.open_complaints > 0 ? "text-danger" : "text-text-primary"}`}
                                                    >
                                                        {
                                                            qcSummary.open_complaints
                                                        }
                                                    </p>
                                                </div>
                                            </div>

                                            {qcSummary.recent_packages
                                                .length === 0 ? (
                                                <div className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface-muted/50 px-3 py-2.5 text-[12.5px] text-text-muted">
                                                    <span className="flex items-center gap-2">
                                                        <ShieldCheck className="h-4 w-4 text-navy" />
                                                        Belum ada paket QC
                                                        tercatat hari ini.
                                                    </span>
                                                    <Link
                                                        href="/agen/qc"
                                                        className="shrink-0 font-medium text-navy hover:underline"
                                                    >
                                                        Mulai QC →
                                                    </Link>
                                                </div>
                                            ) : (
                                                <div className="divide-y divide-border-subtle">
                                                    {qcSummary.recent_packages.map(
                                                        (pkg) => {
                                                            const b =
                                                                qcStatusBadge(
                                                                    pkg.status,
                                                                );
                                                            return (
                                                                <Link
                                                                    key={pkg.id}
                                                                    href="/agen/qc"
                                                                    className="flex items-center justify-between gap-2 py-2 first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                                >
                                                                    <div className="min-w-0">
                                                                        <p className="truncate font-mono text-[12.5px] font-semibold text-text-primary">
                                                                            {
                                                                                pkg.internal_code
                                                                            }
                                                                            {pkg.order_ref
                                                                                ? ` · ${pkg.order_ref}`
                                                                                : ""}
                                                                        </p>
                                                                        {pkg.hold_reason && (
                                                                            <p className="truncate text-[11.5px] text-danger">
                                                                                {
                                                                                    pkg.hold_reason
                                                                                }
                                                                            </p>
                                                                        )}
                                                                    </div>
                                                                    <span
                                                                        className={`shrink-0 rounded border px-1.5 py-0.5 text-[10.5px] font-medium ${b.cls}`}
                                                                    >
                                                                        {
                                                                            b.label
                                                                        }
                                                                    </span>
                                                                </Link>
                                                            );
                                                        },
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </SectionCard>

                                {/* KARTU BARU: Jadwal 3 Hari Ini (LIVE, Konten, dan Upload Terjadwal) */}
                                {todaySchedule && (
                                    <SectionCard
                                        title="Jadwal 3 Hari Ini"
                                        action={
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <div className="no-scrollbar inline-flex max-w-full items-center overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted/70 p-0.5">
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setScheduleTab(
                                                                "live",
                                                            )
                                                        }
                                                        className={pillBtn(
                                                            scheduleTab ===
                                                                "live",
                                                        )}
                                                    >
                                                        LIVE (
                                                        {
                                                            todaySchedule
                                                                .live_items
                                                                .length
                                                        }
                                                        )
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setScheduleTab(
                                                                "content",
                                                            )
                                                        }
                                                        className={pillBtn(
                                                            scheduleTab ===
                                                                "content",
                                                        )}
                                                    >
                                                        Konten (
                                                        {
                                                            todaySchedule
                                                                .content_items
                                                                .length
                                                        }
                                                        )
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setScheduleTab(
                                                                "upload",
                                                            )
                                                        }
                                                        className={pillBtn(
                                                            scheduleTab ===
                                                                "upload",
                                                        )}
                                                    >
                                                        Upload (
                                                        {
                                                            todaySchedule
                                                                .upload_items
                                                                .length
                                                        }
                                                        )
                                                    </button>
                                                </div>
                                                <Link
                                                    href="/tasks?mode=timeline"
                                                    className="text-[12.5px] font-medium text-navy hover:underline"
                                                >
                                                    Timeline →
                                                </Link>
                                            </div>
                                        }
                                    >
                                        {scheduleTab === "live" &&
                                            (todaySchedule.live_items.length ===
                                            0 ? (
                                                <div className="flex items-center justify-between gap-2 py-3 text-[12.5px] text-text-muted">
                                                    <span className="flex items-center gap-2">
                                                        <Radio className="h-4 w-4 text-navy" />
                                                        Belum ada jadwal host
                                                        LIVE 3 hari ke depan.
                                                    </span>
                                                    <Link
                                                        href="/tasks?mode=live"
                                                        className="shrink-0 font-medium text-navy hover:underline"
                                                    >
                                                        Atur LIVE →
                                                    </Link>
                                                </div>
                                            ) : (
                                                <div className="divide-y divide-border-subtle">
                                                    {todaySchedule.live_items.map(
                                                        (item) => (
                                                            <Link
                                                                key={item.id}
                                                                href={item.href}
                                                                className="flex items-start justify-between gap-3 py-2.5 first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                            >
                                                                <div className="min-w-0 flex-1">
                                                                    <p className="truncate text-[13.5px] font-medium text-text-primary">
                                                                        {
                                                                            item.title
                                                                        }
                                                                    </p>
                                                                    <p className="mt-0.5 truncate text-[12px] text-text-muted">
                                                                        {
                                                                            item.person
                                                                        }{" "}
                                                                        ·{" "}
                                                                        {
                                                                            item.platform
                                                                        }
                                                                    </p>
                                                                </div>
                                                                <div className="shrink-0 text-right">
                                                                    <span
                                                                        className={`inline-block rounded px-1.5 py-0.5 text-[10.5px] font-semibold ${
                                                                            item.status ===
                                                                            "Hari ini"
                                                                                ? "bg-navy text-white"
                                                                                : "bg-surface-muted text-text-secondary"
                                                                        }`}
                                                                    >
                                                                        {item.status ===
                                                                        "Hari ini"
                                                                            ? "Hari ini"
                                                                            : formatShortDateId(
                                                                                  item.date,
                                                                              )}
                                                                    </span>
                                                                    <p className="mt-0.5 text-[11.5px] text-text-muted tabular-nums">
                                                                        {
                                                                            item.time_label
                                                                        }
                                                                    </p>
                                                                </div>
                                                            </Link>
                                                        ),
                                                    )}
                                                </div>
                                            ))}

                                        {scheduleTab === "content" &&
                                            (todaySchedule.content_items
                                                .length === 0 ? (
                                                <div className="flex items-center justify-between gap-2 py-3 text-[12.5px] text-text-muted">
                                                    <span className="flex items-center gap-2">
                                                        <Clapperboard className="h-4 w-4 text-navy" />
                                                        Belum ada agenda konten
                                                        3 hari ke depan.
                                                    </span>
                                                    <Link
                                                        href="/tasks?mode=content"
                                                        className="shrink-0 font-medium text-navy hover:underline"
                                                    >
                                                        Buka Konten →
                                                    </Link>
                                                </div>
                                            ) : (
                                                <div className="divide-y divide-border-subtle">
                                                    {todaySchedule.content_items.map(
                                                        (item) => (
                                                            <Link
                                                                key={item.id}
                                                                href={item.href}
                                                                className="flex items-start justify-between gap-3 py-2.5 first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                            >
                                                                <div className="min-w-0 flex-1">
                                                                    <p className="truncate text-[13.5px] font-medium text-text-primary">
                                                                        {
                                                                            item.title
                                                                        }
                                                                    </p>
                                                                    <p className="mt-0.5 truncate text-[12px] text-text-muted">
                                                                        {
                                                                            item.person
                                                                        }
                                                                        {item
                                                                            .platforms
                                                                            .length >
                                                                        0
                                                                            ? ` · ${item.platforms.join(", ")}`
                                                                            : ""}
                                                                    </p>
                                                                </div>
                                                                <div className="shrink-0 text-right">
                                                                    <span className="inline-block rounded border border-border-subtle bg-surface-muted px-1.5 py-0.5 text-[10.5px] font-medium text-text-secondary">
                                                                        {formatShortDateId(
                                                                            item.date,
                                                                        )}
                                                                    </span>
                                                                    <p className="mt-0.5 text-[11px] text-text-muted">
                                                                        {
                                                                            item.status
                                                                        }
                                                                    </p>
                                                                </div>
                                                            </Link>
                                                        ),
                                                    )}
                                                </div>
                                            ))}

                                        {scheduleTab === "upload" &&
                                            (todaySchedule.upload_items
                                                .length === 0 ? (
                                                <div className="flex items-center justify-between gap-2 py-3 text-[12.5px] text-text-muted">
                                                    <span className="flex items-center gap-2">
                                                        <CalendarClock className="h-4 w-4 text-navy" />
                                                        Belum ada antrean upload
                                                        terjadwal.
                                                    </span>
                                                    <Link
                                                        href="/tasks?mode=upload"
                                                        className="shrink-0 font-medium text-navy hover:underline"
                                                    >
                                                        Jadwalkan →
                                                    </Link>
                                                </div>
                                            ) : (
                                                <div className="divide-y divide-border-subtle">
                                                    {todaySchedule.upload_items.map(
                                                        (post) => (
                                                            <Link
                                                                key={post.id}
                                                                href={post.href}
                                                                className="flex items-start justify-between gap-3 py-2.5 first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                            >
                                                                <div className="min-w-0 flex-1">
                                                                    <p className="truncate text-[13.5px] font-medium text-text-primary">
                                                                        {
                                                                            post.title
                                                                        }
                                                                    </p>
                                                                    <p className="mt-0.5 text-[12px] text-text-muted">
                                                                        {
                                                                            post.platform
                                                                        }
                                                                    </p>
                                                                </div>
                                                                <div className="shrink-0 text-right tabular-nums">
                                                                    <span className="inline-block rounded border border-navy/20 bg-indigo-50 px-1.5 py-0.5 text-[10.5px] font-semibold text-navy">
                                                                        {formatShortDateId(
                                                                            post.date,
                                                                        )}
                                                                    </span>
                                                                    <p className="mt-0.5 text-[11.5px] text-text-muted">
                                                                        {
                                                                            post.time_label
                                                                        }
                                                                    </p>
                                                                </div>
                                                            </Link>
                                                        ),
                                                    )}
                                                </div>
                                            ))}
                                    </SectionCard>
                                )}
                            </div>
                        </div>

                        {/* Grid 3 Kolom Seimbang (Tanpa Duplikasi Produk): Stok Kritis | Pergerakan Produk | Radar Marketing & AI */}
                        <div className="grid grid-cols-1 items-stretch gap-4 sm:gap-5 lg:grid-cols-3">
                            {/* Kolom 1: Stok Hampir Habis dengan Bar Indikator */}
                            <SectionCard
                                title="Stok Hampir Habis"
                                action={
                                    <Link
                                        href="/inventory?filter=low_stock"
                                        className="text-[12.5px] font-medium text-navy hover:underline"
                                    >
                                        Stok Gudang →
                                    </Link>
                                }
                            >
                                {lowStockItems.length === 0 ? (
                                    <div className="flex flex-col items-center justify-center py-6 text-center">
                                        <CheckCircle2 className="h-6 w-6 text-success/80" />
                                        <p className="mt-2 text-[13px] font-medium text-text-primary">
                                            Semua stok gudang aman.
                                        </p>
                                    </div>
                                ) : (
                                    <div className="space-y-3">
                                        <div className="divide-y divide-border-subtle">
                                            {lowStockItems.map((item) => {
                                                const isOut =
                                                    item.effective_stock <= 0;
                                                const ratio =
                                                    item.safety_buffer > 0
                                                        ? Math.min(
                                                              100,
                                                              Math.round(
                                                                  (item.effective_stock /
                                                                      item.safety_buffer) *
                                                                      100,
                                                              ),
                                                          )
                                                        : isOut
                                                          ? 0
                                                          : 30;
                                                return (
                                                    <Link
                                                        key={item.id}
                                                        href={`/inventory?search=${encodeURIComponent(item.sku)}`}
                                                        className="block py-2.5 transition-colors first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                    >
                                                        <div className="flex items-start justify-between gap-2 text-[13px]">
                                                            <div className="min-w-0 flex-1">
                                                                <p className="truncate font-medium text-text-primary">
                                                                    {item.name}
                                                                </p>
                                                                <p className="mt-0.5 font-mono text-[11.5px] text-text-muted">
                                                                    {item.sku}
                                                                    {item.safety_buffer >
                                                                    0
                                                                        ? ` · min ${item.safety_buffer}`
                                                                        : ""}
                                                                </p>
                                                            </div>
                                                            <span
                                                                className={`shrink-0 rounded px-1.5 py-0.5 text-[11.5px] font-semibold whitespace-nowrap tabular-nums ${
                                                                    isOut
                                                                        ? "bg-rose-50 text-danger"
                                                                        : "bg-amber-50 text-amber-800"
                                                                }`}
                                                            >
                                                                {isOut
                                                                    ? "Habis · 0 pcs"
                                                                    : `Sisa ${item.effective_stock} pcs`}
                                                            </span>
                                                        </div>
                                                        <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                                            <div
                                                                className={`h-full rounded-full ${isOut ? "bg-danger" : "bg-amber-500"}`}
                                                                style={{
                                                                    width: `${Math.max(isOut ? 6 : 12, ratio)}%`,
                                                                }}
                                                            />
                                                        </div>
                                                    </Link>
                                                );
                                            })}
                                        </div>
                                        <div className="flex items-center justify-between gap-2 border-t border-border-subtle pt-2.5 text-[12px]">
                                            <Link
                                                href="/warehouse"
                                                className="font-medium text-text-secondary hover:text-navy hover:underline"
                                            >
                                                Opname dan Gudang
                                            </Link>
                                            <Link
                                                href="/inventory?open=import"
                                                className="inline-flex items-center gap-1 font-medium text-navy hover:underline"
                                            >
                                                Catat Stok Masuk{" "}
                                                <ArrowRight className="h-3 w-3" />
                                            </Link>
                                        </div>
                                    </div>
                                )}
                            </SectionCard>

                            {/* Kolom 2: Pergerakan Produk (Gabungan Penjualan 7 Hari + Sering Dikemas — Tanpa Duplikasi) */}
                            <SectionCard
                                title="Pergerakan Produk"
                                action={
                                    <div className="no-scrollbar inline-flex max-w-full items-center overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted/70 p-0.5">
                                        {salesSnapshot && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setProductTab("sales")
                                                }
                                                className={pillBtn(
                                                    productTab === "sales",
                                                )}
                                            >
                                                Terjual
                                            </button>
                                        )}
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setProductTab("packed")
                                            }
                                            className={pillBtn(
                                                productTab === "packed",
                                            )}
                                        >
                                            Sering Dikemas
                                        </button>
                                    </div>
                                }
                            >
                                {productTab === "sales" && salesSnapshot ? (
                                    <SalesSnapshotBody
                                        snapshot={salesSnapshot}
                                    />
                                ) : topUnitMovers.length === 0 ? (
                                    <p className="py-4 text-center text-[13px] text-text-muted">
                                        Belum ada pergerakan barang keluar.
                                    </p>
                                ) : (
                                    <div className="divide-y divide-border-subtle">
                                        {topUnitMovers.map((m) => {
                                            const pct = Math.max(
                                                8,
                                                Math.round(
                                                    (m.qty / maxPackedQty) *
                                                        100,
                                                ),
                                            );
                                            return (
                                                <div
                                                    key={m.sku}
                                                    className="py-2.5 first:pt-0 last:pb-0"
                                                >
                                                    <div className="flex items-start justify-between gap-2 text-[13px]">
                                                        <div className="min-w-0 flex-1">
                                                            <p className="truncate font-medium text-text-primary">
                                                                {m.product_name}
                                                            </p>
                                                            <p className="mt-0.5 font-mono text-[11.5px] text-text-muted">
                                                                {m.sku}
                                                            </p>
                                                        </div>
                                                        <span className="shrink-0 font-semibold whitespace-nowrap text-navy tabular-nums">
                                                            {m.qty} pcs
                                                        </span>
                                                    </div>
                                                    <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                                        <div
                                                            className="h-full rounded-full bg-navy"
                                                            style={{
                                                                width: `${pct}%`,
                                                            }}
                                                        />
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </SectionCard>

                            {/* Kolom 3 (BARU): Radar Marketing, Affiliate, dan AI Konten */}
                            <SectionCard
                                title="Radar Marketing dan AI"
                                action={
                                    <Link
                                        href="/ai-marketing"
                                        className="text-[12.5px] font-medium text-navy hover:underline"
                                    >
                                        AI Konten →
                                    </Link>
                                }
                            >
                                <div className="space-y-3.5">
                                    <div className="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-border-subtle bg-border-subtle">
                                        <Link
                                            href="/affiliates"
                                            className="bg-surface p-3 transition-colors hover:bg-surface-muted/60"
                                        >
                                            <p className="text-[11.5px] text-text-muted">
                                                Follow-up Affiliate
                                            </p>
                                            <p
                                                className={`mt-1 text-[18px] leading-none font-semibold tabular-nums ${(marketingRadar?.affiliate_due_followup ?? 0) > 0 ? "text-amber-700" : "text-text-primary"}`}
                                            >
                                                {marketingRadar?.affiliate_due_followup ??
                                                    0}
                                            </p>
                                            <p className="mt-1 text-[11px] text-text-muted">
                                                jatuh tempo hari ini
                                            </p>
                                        </Link>
                                        <Link
                                            href="/affiliates/forms"
                                            className="bg-surface p-3 transition-colors hover:bg-surface-muted/60"
                                        >
                                            <p className="text-[11.5px] text-text-muted">
                                                Form Affiliate Baru
                                            </p>
                                            <p
                                                className={`mt-1 text-[18px] leading-none font-semibold tabular-nums ${(marketingRadar?.affiliate_new_submissions ?? 0) > 0 ? "text-navy" : "text-text-primary"}`}
                                            >
                                                {marketingRadar?.affiliate_new_submissions ??
                                                    0}
                                            </p>
                                            <p className="mt-1 text-[11px] text-text-muted">
                                                menunggu verifikasi
                                            </p>
                                        </Link>
                                        <Link
                                            href="/affiliates"
                                            className="bg-surface p-3 transition-colors hover:bg-surface-muted/60"
                                        >
                                            <p className="text-[11.5px] text-text-muted">
                                                Kontak 7 Hari
                                            </p>
                                            <p className="mt-1 text-[18px] leading-none font-semibold text-text-primary tabular-nums">
                                                {marketingRadar?.affiliate_contacted_7d ??
                                                    0}
                                            </p>
                                            <p className="mt-1 text-[11px] text-text-muted">
                                                kreator dihubungi
                                            </p>
                                        </Link>
                                        <Link
                                            href="/ai-marketing"
                                            className="bg-surface p-3 transition-colors hover:bg-surface-muted/60"
                                        >
                                            <p className="text-[11.5px] text-text-muted">
                                                AI Konten Perlu Cek
                                            </p>
                                            <p
                                                className={`mt-1 text-[18px] leading-none font-semibold tabular-nums ${(marketingRadar?.ai_jobs_attention ?? 0) > 0 ? "text-amber-700" : "text-text-primary"}`}
                                            >
                                                {marketingRadar?.ai_jobs_attention ??
                                                    0}
                                            </p>
                                            <p className="mt-1 text-[11px] text-text-muted">
                                                {marketingRadar?.ai_jobs_running ??
                                                    0}{" "}
                                                sedang berjalan
                                            </p>
                                        </Link>
                                    </div>

                                    <div>
                                        <p className="mb-2 flex items-center gap-1.5 text-[11.5px] font-semibold tracking-wide text-text-muted uppercase">
                                            <Sparkles className="h-3.5 w-3.5 text-navy" />
                                            Pekerjaan Tim AI Terbaru
                                        </p>
                                        {(marketingRadar?.recent_ai_jobs
                                            .length ?? 0) === 0 ? (
                                            <div className="flex items-center justify-between gap-2 rounded-lg border border-border-subtle bg-surface-muted/50 px-3 py-2.5 text-[12px] text-text-muted">
                                                <span>
                                                    Belum ada pekerjaan AI
                                                    Marketing.
                                                </span>
                                                <Link
                                                    href="/ai-marketing"
                                                    className="shrink-0 font-medium text-navy hover:underline"
                                                >
                                                    Mulai →
                                                </Link>
                                            </div>
                                        ) : (
                                            <div className="divide-y divide-border-subtle">
                                                {marketingRadar?.recent_ai_jobs.map(
                                                    (job) => {
                                                        const b = aiJobBadge(
                                                            job.status,
                                                        );
                                                        return (
                                                            <Link
                                                                key={job.id}
                                                                href={job.href}
                                                                className="flex items-center justify-between gap-2 py-2 first:pt-0 last:pb-0 hover:bg-surface-muted/40"
                                                            >
                                                                <p className="min-w-0 flex-1 truncate text-[12.5px] font-medium text-text-primary">
                                                                    {
                                                                        job.product_name
                                                                    }
                                                                </p>
                                                                <span
                                                                    className={`shrink-0 rounded border px-1.5 py-0.5 text-[10.5px] font-medium ${b.cls}`}
                                                                >
                                                                    {b.label}
                                                                </span>
                                                            </Link>
                                                        );
                                                    },
                                                )}
                                            </div>
                                        )}
                                    </div>

                                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border-subtle pt-2.5 text-[12px]">
                                        <Link
                                            href="/affiliates"
                                            className="inline-flex items-center gap-1 font-medium text-text-secondary hover:text-navy hover:underline"
                                        >
                                            <Users className="h-3.5 w-3.5" />
                                            Buka Affiliate
                                        </Link>
                                        <Link
                                            href="/live"
                                            className="inline-flex items-center gap-1 font-medium text-navy hover:underline"
                                        >
                                            LIVE dan Konten{" "}
                                            <ArrowRight className="h-3 w-3" />
                                        </Link>
                                    </div>
                                </div>
                            </SectionCard>
                        </div>

                        {/* Ringkasan AI Operasional dan Pengingat Kelengkapan Data */}
                        <DailyBriefingCard role="karyawan" />
                        <DataReminders />

                        {/* Katalog dan Stok Website junso.id dengan Filter Cepat & Indikator Selisih */}
                        {webOpsOverview && (
                            <SectionCard
                                title="Katalog dan Stok Website junso.id"
                                subtitle={`${webOpsOverview.products} produk · ${webOpsOverview.web_stock_total.toLocaleString("id-ID")} pcs stok web · ${webOpsOverview.customers_count} pelanggan (${webOpsOverview.active_members} VIP)`}
                                action={
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {webProducts.length > 0 && (
                                            <div className="no-scrollbar inline-flex max-w-full items-center overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted/70 p-0.5">
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setWebStockFilter("all")
                                                    }
                                                    className={pillBtn(
                                                        webStockFilter ===
                                                            "all",
                                                    )}
                                                >
                                                    Semua ({webProducts.length})
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setWebStockFilter(
                                                            "diff",
                                                        )
                                                    }
                                                    className={pillBtn(
                                                        webStockFilter ===
                                                            "diff",
                                                    )}
                                                >
                                                    Selisih ({webDiffCount})
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        setWebStockFilter(
                                                            "empty",
                                                        )
                                                    }
                                                    className={pillBtn(
                                                        webStockFilter ===
                                                            "empty",
                                                    )}
                                                >
                                                    Kosong ({webEmptyCount})
                                                </button>
                                            </div>
                                        )}
                                        <Link
                                            href="/inventory"
                                            className="text-[12.5px] font-medium text-navy hover:underline"
                                        >
                                            Kelola Stok →
                                        </Link>
                                    </div>
                                }
                            >
                                {filteredWebProducts.length === 0 ? (
                                    <p className="py-4 text-center text-[13px] text-text-muted">
                                        {webStockFilter === "diff"
                                            ? "Semua stok website sudah selaras dengan stok gudang."
                                            : webStockFilter === "empty"
                                              ? "Tidak ada produk dengan stok kosong."
                                              : "Belum ada produk website tersinkron."}
                                    </p>
                                ) : (
                                    <div className="grid grid-cols-1 gap-px overflow-hidden rounded-lg border border-border-subtle bg-border-subtle sm:grid-cols-2 lg:grid-cols-4">
                                        {filteredWebProducts.map((item) => {
                                            const isDiff =
                                                item.web_stock !==
                                                item.warehouse_stock;
                                            const isEmpty =
                                                item.web_stock <= 0 ||
                                                item.warehouse_stock <= 0;
                                            return (
                                                <Link
                                                    key={item.id}
                                                    href={`/inventory?search=${encodeURIComponent(item.sku)}`}
                                                    className="bg-surface p-3.5 transition-colors duration-150 hover:bg-surface-muted/60"
                                                >
                                                    <div className="flex items-center justify-between gap-1.5">
                                                        <span className="truncate font-mono text-[11px] font-medium text-navy">
                                                            {item.sku}
                                                        </span>
                                                        {isEmpty ? (
                                                            <span className="inline-flex shrink-0 items-center gap-0.5 rounded bg-rose-50 px-1.5 py-0.5 text-[10.5px] font-semibold text-danger">
                                                                <AlertTriangle className="h-3 w-3" />
                                                                Kosong
                                                            </span>
                                                        ) : isDiff ? (
                                                            <span className="shrink-0 rounded bg-amber-50 px-1.5 py-0.5 text-[10.5px] font-semibold text-amber-800">
                                                                Selisih
                                                            </span>
                                                        ) : (
                                                            <span className="shrink-0 rounded bg-emerald-50 px-1.5 py-0.5 text-[10.5px] font-medium text-success">
                                                                Selaras
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="mt-1 truncate text-[13px] font-medium text-text-primary">
                                                        {item.name}
                                                    </p>
                                                    <div className="mt-1.5 flex items-center justify-between gap-2 text-[12px] text-text-muted tabular-nums">
                                                        <span>
                                                            Web:{" "}
                                                            <strong
                                                                className={`font-semibold ${item.web_stock <= 0 ? "text-danger" : "text-text-primary"}`}
                                                            >
                                                                {item.web_stock}
                                                            </strong>
                                                        </span>
                                                        <span>
                                                            Gudang:{" "}
                                                            <strong
                                                                className={`font-semibold ${item.warehouse_stock <= 0 ? "text-danger" : "text-text-primary"}`}
                                                            >
                                                                {
                                                                    item.warehouse_stock
                                                                }
                                                            </strong>{" "}
                                                            pcs
                                                        </span>
                                                    </div>
                                                </Link>
                                            );
                                        })}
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
