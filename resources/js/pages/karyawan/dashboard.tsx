import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ClipboardCheck,
    MessageSquare,
    RefreshCw,
    Truck,
} from 'lucide-react';
import { PageHeader, SectionCard, WorkflowStepsBar } from '@/components/ui';
import { isStaffNavigablePath } from '@/components/owner-note-widgets';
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
            <Head title="Kerja Hari Ini (Staf)" />

            <div className="space-y-5">
                <PageHeader
                    context={`Staf Operasional · ${auth.user?.name}`}
                    title="Panduan Kerja Hari Ini"
                    description="Ikuti urutan kerja harian di bawah: selesaikan tugas dari Owner, kemas paket siap kirim, lalu pantau stok di rak gudang."
                    actions={
                        <>
                            <Link
                                href="/tasks"
                                className="inline-flex items-center gap-1.5 rounded-xl border border-teal-200 bg-teal-50/70 px-3.5 py-2 text-xs font-bold text-teal-800 hover:bg-teal-100/70"
                            >
                                <ClipboardCheck className="h-3.5 w-3.5" />
                                Buka Semua Tugas
                            </Link>
                            <button
                                type="button"
                                onClick={() => router.post('/orders/sync-all')}
                                className="inline-flex items-center gap-1.5 rounded-xl bg-teal-700 px-4 py-2 text-xs font-bold text-white hover:bg-teal-800"
                            >
                                <RefreshCw className="h-3.5 w-3.5" />
                                Perbarui Daftar Paket
                            </button>
                        </>
                    }
                />

                {/* Urutan Proses Kerja Harian Staf */}
                <WorkflowStepsBar
                    heading="Urutan kerja yang perlu dilakukan:"
                    steps={[
                        {
                            step: 1,
                            title: 'Cek Tugas dari Owner',
                            hint: 'Kerjakan tugas aktif & tulis balasan bila ada kendala.',
                            count: opsKpis.tasks_active,
                            countLabel: 'tugas aktif',
                            href: '/tasks',
                            tone: 'teal',
                        },
                        {
                            step: 2,
                            title: 'Kemas & Buat Resi Paket',
                            hint: 'Siapkan paket yang sudah lunas lalu cetak resi.',
                            count: opsKpis.ready_to_ship,
                            countLabel: 'paket siap kirim',
                            href: '/orders?status=ready_to_ship',
                            tone: 'indigo',
                        },
                        {
                            step: 3,
                            title: 'Cek Rak Stok Menipis',
                            hint: 'Cocokkan stok fisik gudang dengan jumlah di sistem.',
                            count: opsKpis.low_stock_count,
                            countLabel: 'perlu dicek',
                            href: '/inventory?filter=low_stock',
                            tone: 'amber',
                        },
                    ]}
                />

                {/* 4 Ringkasan Angka Operasional */}
                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <Link
                        href="/tasks"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 hover:border-teal-600/40"
                    >
                        <p className="text-xs font-medium text-text-muted">
                            Tugas Aktif Saya
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-bold text-teal-700">
                            {opsKpis.tasks_active}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {opsKpis.tasks_submitted} menunggu dicek ·{' '}
                            {opsKpis.tasks_completed} selesai
                        </p>
                    </Link>

                    <Link
                        href="/orders?status=ready_to_ship"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 hover:border-teal-600/40"
                    >
                        <p className="text-xs font-medium text-text-muted">
                            Paket Siap Dikemas
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-bold text-text-primary">
                            {opsKpis.ready_to_ship}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            {opsKpis.new_orders_today} pesanan baru hari ini
                        </p>
                    </Link>

                    <Link
                        href="/inventory?filter=low_stock"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 hover:border-teal-600/40"
                    >
                        <p className="text-xs font-medium text-text-muted">
                            Barang Hampir Habis
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-bold text-rose-700">
                            {opsKpis.low_stock_count}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Segera cek fisik di rak gudang
                        </p>
                    </Link>

                    <Link
                        href="/customers"
                        className="rounded-2xl border border-border-subtle bg-surface p-4 hover:border-teal-600/40"
                    >
                        <p className="text-xs font-medium text-text-muted">
                            Data Pelanggan
                        </p>
                        <p className="tabular-nums mt-1 text-2xl font-bold text-text-primary">
                            {opsKpis.total_customers}
                        </p>
                        <p className="mt-0.5 text-[11px] text-text-muted">
                            Untuk layanan tanya jawab WA
                        </p>
                    </Link>
                </div>

                {/* Daftar Tugas + Antrean Pengiriman */}
                <div className="grid gap-5 lg:grid-cols-12">
                    <SectionCard
                        title="Tugas Harian Saya dari Owner"
                        subtitle="Klik Mulai Kerjakan saat mulai, lalu Laporkan Selesai bila sudah beres"
                        className="lg:col-span-6"
                        action={
                            <Link
                                href="/tasks"
                                className="text-xs font-semibold text-teal-700 hover:underline"
                            >
                                Lihat Semua Tugas →
                            </Link>
                        }
                    >
                        {myTasks.length === 0 ? (
                            <p className="py-8 text-center text-xs text-text-muted">
                                Belum ada tugas dari Owner hari ini. Silakan
                                lanjut cek paket siap kirim.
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
                                                <span className="rounded border border-teal-200 bg-teal-50 px-2 py-0.5 text-[10px] font-bold text-teal-800 uppercase">
                                                    {t.status_label}
                                                </span>
                                                {t.is_pinned_note && (
                                                    <span className="rounded border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-bold text-navy uppercase">
                                                        Note Penting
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
                                        <p className="mt-1 text-[11px] text-text-muted">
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
                                            {isStaffNavigablePath(
                                                t.source_path,
                                            ) &&
                                                t.source_path &&
                                                t.source_label && (
                                                    <Link
                                                        href={t.source_path}
                                                        className="rounded-lg border border-teal-200 bg-teal-50 px-2.5 py-1 text-[11px] font-semibold text-teal-800"
                                                    >
                                                        Buka {t.source_label}
                                                    </Link>
                                                )}
                                            <Link
                                                href="/tasks"
                                                className="rounded-lg border border-border-subtle bg-surface px-2.5 py-1 text-[11px] font-semibold text-text-primary"
                                            >
                                                Balas Pesan
                                            </Link>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Paket yang Perlu Dikemas & Dikirim"
                        subtitle="Pesanan lunas yang menunggu nomor resi pengiriman"
                        className="lg:col-span-6"
                        action={
                            <Link
                                href="/orders"
                                className="text-xs font-semibold text-teal-700 hover:underline"
                            >
                                Lihat Semua Pesanan →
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
                                                    className="font-mono text-xs font-bold text-teal-800 hover:underline"
                                                >
                                                    {order.order_number}
                                                </Link>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${channelBadgeClass(order.channel_code)}`}
                                                >
                                                    {order.channel_name}
                                                </span>
                                                <span
                                                    className={`rounded border px-1.5 py-0.5 text-[9px] font-semibold uppercase ${statusBadgeClass(order.status_unified)}`}
                                                >
                                                    {order.status_label}
                                                </span>
                                            </div>
                                            <p className="mt-0.5 text-xs text-text-muted">
                                                {order.buyer_name} (
                                                {order.shipping_city || '—'}) ·{' '}
                                                {order.items_count} barang ·{' '}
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
                                                Buat Resi
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>
                </div>

                {/* Stok Gudang Hampir Habis & Barang Terlaris Dikemas */}
                <div className="grid gap-5 lg:grid-cols-2">
                    <SectionCard
                        title="Barang yang Stoknya Hampir Habis"
                        subtitle="Periksa stok fisik di rak dan perbarui bila perlu"
                        action={
                            <Link
                                href="/inventory"
                                className="text-xs font-semibold text-teal-700 hover:underline"
                            >
                                Buka Stok Gudang →
                            </Link>
                        }
                    >
                        {lowStockItems.length === 0 ? (
                            <p className="py-4 text-xs text-text-muted">
                                Semua barang masih di atas batas aman gudang.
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
                                        <span className="tabular-nums font-bold text-rose-700">
                                            Sisa {item.effective_stock} pcs
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </SectionCard>

                    <SectionCard
                        title="Barang Paling Sering Dikemas"
                        subtitle="Produk dengan pergerakan keluar terbanyak untuk persiapan rak"
                    >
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
                                        <span className="tabular-nums font-bold text-teal-700">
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
