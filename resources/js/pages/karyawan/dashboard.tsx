import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Boxes,
    ClipboardCheck,
    MessageSquare,
    PackageCheck,
    RefreshCw,
    Truck,
} from 'lucide-react';
import { SectionCard } from '@/components/ui';
import {
    channelBadgeClass,
    formatDateTime,
    statusBadgeClass,
} from '@/lib/format';
import type { DailyTaskPreview, SharedProps } from '@/types';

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
};

export default function KaryawanDashboard() {
    const {
        auth,
        opsKpis,
        myTasks,
        readyQueue,
        lowStockItems,
        topUnitMovers,
    } = usePage<KaryawanDashboardProps>().props;

    return (
        <>
            <Head title="Ruang Kerja Karyawan" />

            <div className="space-y-6">
                {/* Shift Emerald Header khusus Karyawan (visibly distinct dari Owner & Admin) */}
                <div className="flex flex-col justify-between gap-4 rounded-2xl bg-gradient-to-br from-teal-700 via-emerald-700 to-teal-900 p-5 text-white shadow-lg sm:flex-row sm:items-center sm:p-6">
                    <div>
                        <span className="inline-flex items-center gap-1.5 rounded-full bg-white/20 px-3 py-0.5 text-[10px] font-bold tracking-wider uppercase">
                            <PackageCheck className="h-3.5 w-3.5" />
                            Shift Operasional Karyawan
                        </span>
                        <h1 className="mt-2 text-xl font-extrabold sm:text-2xl">
                            Halo, {auth.user?.name}
                        </h1>
                        <p className="mt-1 text-xs text-teal-50/90">
                            Kerjakan tugas harian dari Owner, kirim feedback
                            hasil kerja, cetak resi pengiriman, dan pantau stok
                            gudang.
                        </p>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <Link
                            href="/tasks"
                            className="inline-flex items-center gap-1.5 rounded-xl bg-white px-4 py-2 text-xs font-bold text-teal-800 hover:bg-teal-50"
                        >
                            <ClipboardCheck className="h-3.5 w-3.5" />
                            Tugas &amp; Feedback
                        </Link>
                        <button
                            type="button"
                            onClick={() => router.post('/orders/sync-all')}
                            className="inline-flex items-center gap-1.5 rounded-xl border border-white/30 bg-white/10 px-4 py-2 text-xs font-bold text-white hover:bg-white/20"
                        >
                            <RefreshCw className="h-3.5 w-3.5" />
                            Sinkron Order
                        </button>
                    </div>
                </div>

                {/* 4 Kartu Operasional Karyawan */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Link
                        href="/tasks"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-teal-600/40"
                    >
                        <p className="text-xs font-medium text-text-muted">
                            Tugas Aktif Saya
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-extrabold text-teal-700">
                            {opsKpis.tasks_active}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {opsKpis.tasks_submitted} dilaporkan ·{' '}
                            {opsKpis.tasks_completed} selesai
                        </p>
                    </Link>

                    <Link
                        href="/orders?status=ready_to_ship"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-teal-600/40"
                    >
                        <p className="text-xs font-medium text-text-muted">
                            Paket Siap Kirim
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-extrabold text-text-primary">
                            {opsKpis.ready_to_ship}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {opsKpis.new_orders_today} order baru hari ini
                        </p>
                    </Link>

                    <Link
                        href="/inventory"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-teal-600/40"
                    >
                        <p className="text-xs font-medium text-text-muted">
                            SKU Stok Menipis
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-extrabold text-rose-600">
                            {opsKpis.low_stock_count}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Perlu cek fisik di rak gudang
                        </p>
                    </Link>

                    <Link
                        href="/customers"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs hover:border-teal-600/40"
                    >
                        <p className="text-xs font-medium text-text-muted">
                            Data Layanan CRM
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-extrabold text-text-primary">
                            {opsKpis.total_customers}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Profil pelanggan &amp; follow-up WA
                        </p>
                    </Link>
                </div>

                {/* Daftar Tugas Harian + Antrean Packing Cepat */}
                <div className="grid gap-5 lg:grid-cols-12">
                    <SectionCard
                        title="Tugas Harian Saya dari Owner"
                        subtitle="Klik Kerjakan / Laporkan Selesai atau kirim feedback balasan pesan"
                        className="lg:col-span-6"
                        action={
                            <Link
                                href="/tasks"
                                className="text-xs font-bold text-teal-700 hover:underline"
                            >
                                Semua Tugas &amp; Chat →
                            </Link>
                        }
                    >
                        {myTasks.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Belum ada tugas harian dari Owner hari ini.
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
                                                <span className="rounded-md border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-bold text-teal-800 uppercase">
                                                    {t.status_label}
                                                </span>
                                                {t.is_pinned_note && (
                                                    <span className="rounded-md border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-navy uppercase">
                                                        Note Halaman
                                                    </span>
                                                )}
                                            </div>
                                            <span className="inline-flex items-center gap-1 text-[11px] font-semibold text-text-muted">
                                                <MessageSquare className="h-3 w-3 text-teal-700" />
                                                {t.messages_count} balasan
                                            </span>
                                        </div>
                                        <p className="mt-1.5 text-xs font-bold text-text-primary">
                                            {t.title}
                                        </p>
                                        {t.description && (
                                            <p className="mt-0.5 line-clamp-2 text-[11px] text-text-muted">
                                                {t.description}
                                            </p>
                                        )}
                                        <p className="mt-0.5 text-[11px] text-text-muted">
                                            {t.task_date}
                                            {t.due_time
                                                ? ` · Batas ${t.due_time} WIB`
                                                : ''}{' '}
                                            · Dari {t.creator_name}
                                        </p>

                                        <div className="mt-3 flex flex-wrap gap-1.5">
                                            {t.status !== 'in_progress' &&
                                                t.status !== 'completed' && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.patch(
                                                                `/tasks/${t.id}/status`,
                                                                {
                                                                    status: 'in_progress',
                                                                },
                                                            )
                                                        }
                                                        className="rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-[11px] font-bold text-sky-700"
                                                    >
                                                        Mulai Kerjakan
                                                    </button>
                                                )}
                                            {t.status !== 'submitted' &&
                                                t.status !== 'completed' && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            router.patch(
                                                                `/tasks/${t.id}/status`,
                                                                {
                                                                    status: 'submitted',
                                                                },
                                                            )
                                                        }
                                                        className="rounded-lg bg-teal-700 px-3 py-1 text-[11px] font-bold text-white"
                                                    >
                                                        Laporkan Selesai
                                                    </button>
                                                )}
                                            <Link
                                                href="/tasks"
                                                className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-primary"
                                            >
                                                Kirim Feedback
                                            </Link>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Antrean Packing & Resi Pengiriman"
                        subtitle="Pesanan siap dikemas dan dikirim ke kurir"
                        className="lg:col-span-6"
                        action={
                            <Link
                                href="/orders"
                                className="text-xs font-bold text-teal-700 hover:underline"
                            >
                                Semua Pesanan →
                            </Link>
                        }
                    >
                        {readyQueue.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Tidak ada antrean paket menunggu pengiriman saat
                                ini.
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
                                                    className="font-mono text-xs font-bold text-teal-800 hover:underline"
                                                >
                                                    {order.order_number}
                                                </Link>
                                                <span
                                                    className={`rounded-md border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
                                                >
                                                    {order.channel_name}
                                                </span>
                                                <span
                                                    className={`rounded-md border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
                                                >
                                                    {order.status_label}
                                                </span>
                                            </div>
                                            <p className="mt-0.5 text-xs text-text-muted">
                                                {order.buyer_name} (
                                                {order.shipping_city || '—'}) ·{' '}
                                                {order.items_count} item ·{' '}
                                                {formatDateTime(
                                                    order.ordered_at,
                                                )}
                                            </p>
                                        </div>

                                        {order.status_unified ===
                                            'ready_to_ship' && (
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    router.post(
                                                        `/orders/${order.id}/ship`,
                                                    )
                                                }
                                                className="inline-flex shrink-0 items-center gap-1 rounded-lg bg-teal-700 px-3 py-1.5 text-[11px] font-bold text-white hover:bg-teal-800"
                                            >
                                                <Truck className="h-3.5 w-3.5" />
                                                Terbitkan Resi
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>

                {/* Stok Gudang Menipis & Unit Terbanyak Keluar */}
                <div className="grid gap-5 lg:grid-cols-2">
                    <SectionCard
                        title="Cek Stok Gudang Menipis"
                        action={
                            <Link
                                href="/inventory"
                                className="inline-flex items-center gap-1 text-xs font-bold text-teal-700 hover:underline"
                            >
                                <Boxes className="h-3.5 w-3.5" />
                                Kelola Stok →
                            </Link>
                        }
                    >
                        {lowStockItems.length === 0 ? (
                            <p className="py-4 text-xs text-text-muted">
                                Seluruh SKU berada di atas safety buffer.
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
                                        <span className="tabular-nums font-bold text-rose-600">
                                            Sisa {item.effective_stock} pcs
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard title="Produk Paling Sering Dipacking (Unit)">
                        {topUnitMovers.length === 0 ? (
                            <p className="py-4 text-xs text-text-muted">
                                Belum ada pergerakan unit keluar.
                            </p>
                        ) : (
                            <div className="space-y-2">
                                {topUnitMovers.map((m) => (
                                    <div
                                        key={m.sku}
                                        className="flex items-center justify-between rounded-xl bg-surface-muted/50 px-3 py-2 text-xs"
                                    >
                                        <span className="truncate pr-2 font-semibold text-text-primary">
                                            {m.product_name} ({m.sku})
                                        </span>
                                        <span className="tabular-nums font-bold text-teal-700">
                                            {m.qty} pcs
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
