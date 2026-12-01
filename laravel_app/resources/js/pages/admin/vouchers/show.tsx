import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { show as showOrder } from '@/actions/App/Http/Controllers/Admin/OrderController';
import {
    destroy,
    destroyCode,
    exportMethod,
    importMethod,
    show,
    update,
} from '@/actions/App/Http/Controllers/Admin/VoucherController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import {
    BatchFields,
    BatchStatusBadge,
    voucherInput,
    voucherLabel,
} from '@/components/voucher-batch';
import type { BatchFormData } from '@/components/voucher-batch';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as vouchersRoute } from '@/routes/admin/vouchers';
import type { AdminVoucherShowProps, SharedFlash } from '@/types/admin';

function formatDateTime(value: string | null): string {
    if (value === null) {
        return '';
    }

    return new Date(value).toLocaleString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export default function AdminVoucherShow() {
    const { batch, codes, filters, flash } = usePage<
        AdminVoucherShowProps & SharedFlash
    >().props;

    const batchForm = useForm<BatchFormData>({
        name: batch.name,
        amount: batch.amount,
        min_purchase: batch.min_purchase || '',
        expires_on: batch.expires_on ?? '',
        is_active: batch.is_active,
    });

    const importForm = useForm({ codes: '', partner: '' });

    const [search, setSearch] = useState(filters.q);
    const [pendingDelete, setPendingDelete] = useState<{
        id: number;
        code: string;
    } | null>(null);
    const [confirmBatchDelete, setConfirmBatchDelete] = useState(false);

    const saveBatch = (event: React.FormEvent) => {
        event.preventDefault();
        batchForm.post(update(batch.id).url, { preserveScroll: true });
    };

    const importCodes = (event: React.FormEvent) => {
        event.preventDefault();
        importForm.post(importMethod(batch.id).url, {
            preserveScroll: true,
            onSuccess: () => importForm.reset(),
        });
    };

    const applyFilters = (next: { q?: string; status?: string }) => {
        const query = { q: search, status: filters.status, ...next };

        router.get(
            show(batch.id).url,
            Object.fromEntries(
                Object.entries(query).filter(([, value]) => value !== ''),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const available = batch.total_count - batch.used_count;

    return (
        <>
            <Head title={`Voucher ${batch.name}`} />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div className="flex items-center gap-3">
                            <h1 className="font-display text-2xl font-medium text-navy">
                                {batch.name}
                            </h1>
                            <BatchStatusBadge batch={batch} />
                        </div>
                        <p className="mt-1 text-sm text-text-muted">
                            Potongan {formatRupiah(batch.amount)} ·{' '}
                            {batch.used_count} terpakai · {available} tersedia
                            dari {batch.total_count} kode
                        </p>
                    </div>
                    <div className="flex gap-2">
                        <Button variant="outline" asChild>
                            <a href={exportMethod(batch.id).url}>Unduh CSV</a>
                        </Button>
                        {batch.used_count === 0 && (
                            <Button
                                variant="outline"
                                className="text-red-600"
                                onClick={() => setConfirmBatchDelete(true)}
                            >
                                Hapus Batch
                            </Button>
                        )}
                    </div>
                </div>

                {flash?.success && (
                    <p className="border border-navy bg-navy/5 px-4 py-2 text-sm text-navy">
                        {flash.success}
                    </p>
                )}
                {flash?.error && (
                    <p className="border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-700">
                        {flash.error}
                    </p>
                )}

                <div className="grid gap-6 lg:grid-cols-2">
                    <form
                        onSubmit={saveBatch}
                        className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5"
                    >
                        <p className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                            Aturan
                        </p>
                        <BatchFields
                            data={batchForm.data}
                            onChange={(patch) =>
                                batchForm.setData((current) => ({
                                    ...current,
                                    ...patch,
                                }))
                            }
                            errors={batchForm.errors}
                        />
                        <p className="text-xs text-text-muted">
                            Perubahan aturan berlaku untuk pemakaian berikutnya;
                            pesanan yang sudah dibuat tidak berubah.
                        </p>
                        <Button type="submit" disabled={batchForm.processing}>
                            {batchForm.processing
                                ? 'Menyimpan…'
                                : 'Simpan Aturan'}
                        </Button>
                    </form>

                    <form
                        onSubmit={importCodes}
                        className="space-y-4 rounded-xl border border-border-subtle bg-surface p-5"
                    >
                        <p className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                            Tambah Kode
                        </p>
                        <div>
                            <label className={voucherLabel}>Daftar Kode</label>
                            <textarea
                                value={importForm.data.codes}
                                onChange={(e) =>
                                    importForm.setData('codes', e.target.value)
                                }
                                rows={6}
                                className={`${voucherInput} font-mono`}
                                placeholder={'JNS381K742\nJNS914B205\n…'}
                            />
                            <p className="mt-0.5 text-xs text-text-muted">
                                Satu kode per baris (bisa salin kolom dari
                                Excel). Kode yang sudah terdaftar otomatis
                                dilewati.
                            </p>
                            <InputError
                                message={importForm.errors.codes}
                                className="mt-1"
                            />
                        </div>
                        <div>
                            <label className={voucherLabel}>
                                Partner (opsional)
                            </label>
                            <input
                                value={importForm.data.partner}
                                onChange={(e) =>
                                    importForm.setData(
                                        'partner',
                                        e.target.value,
                                    )
                                }
                                className={voucherInput}
                                placeholder="mis. Barbershop Kemang"
                            />
                        </div>
                        <Button type="submit" disabled={importForm.processing}>
                            {importForm.processing
                                ? 'Menambahkan…'
                                : 'Tambah Kode'}
                        </Button>
                    </form>
                </div>

                <section className="space-y-4">
                    <div className="flex flex-wrap items-center gap-3">
                        <p className="mr-auto text-[12px] font-medium tracking-[0.14em] text-navy uppercase">
                            Daftar Kode
                        </p>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                applyFilters({ q: search });
                            }}
                        >
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari kode…"
                                className="border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
                            />
                        </form>
                        <select
                            value={filters.status}
                            onChange={(e) =>
                                applyFilters({ status: e.target.value })
                            }
                            className="border border-border-subtle bg-surface px-3 py-2 text-sm outline-none focus:border-navy"
                        >
                            <option value="">Semua</option>
                            <option value="available">Tersedia</option>
                            <option value="used">Dipakai</option>
                        </select>
                    </div>

                    <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                        <table className="w-full text-left text-sm">
                            <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                                <tr>
                                    <th className="px-4 py-3">Kode</th>
                                    <th className="px-4 py-3">Partner</th>
                                    <th className="px-4 py-3">Status</th>
                                    <th className="px-4 py-3">Pesanan</th>
                                    <th className="px-4 py-3" />
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {codes.data.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={5}
                                            className="px-4 py-10 text-center text-text-muted"
                                        >
                                            Tidak ada kode.
                                        </td>
                                    </tr>
                                ) : (
                                    codes.data.map((code) => (
                                        <tr
                                            key={code.id}
                                            className="hover:bg-surface-muted"
                                        >
                                            <td className="px-4 py-3 font-mono font-medium text-text-primary">
                                                {code.code}
                                            </td>
                                            <td className="px-4 py-3 text-text-muted">
                                                {code.partner ?? ''}
                                            </td>
                                            <td className="px-4 py-3">
                                                <span
                                                    className={`inline-block px-2 py-1 text-[10px] font-medium tracking-[0.08em] uppercase ${
                                                        code.order
                                                            ? 'bg-amber-100 text-amber-800'
                                                            : 'bg-green-100 text-green-800'
                                                    }`}
                                                >
                                                    {code.order
                                                        ? 'Dipakai'
                                                        : 'Tersedia'}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3 text-text-muted">
                                                {code.order && (
                                                    <>
                                                        <Link
                                                            href={
                                                                showOrder(
                                                                    code.order
                                                                        .id,
                                                                ).url
                                                            }
                                                            className="font-medium text-navy hover:underline"
                                                        >
                                                            {
                                                                code.order
                                                                    .order_number
                                                            }
                                                        </Link>
                                                        <span className="block text-xs">
                                                            {
                                                                code.order
                                                                    .status_label
                                                            }{' '}
                                                            ·{' '}
                                                            {formatDateTime(
                                                                code.used_at,
                                                            )}
                                                        </span>
                                                    </>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                {!code.order && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setPendingDelete({
                                                                id: code.id,
                                                                code: code.code,
                                                            })
                                                        }
                                                        className="text-[12px] font-medium tracking-[0.1em] text-red-600 uppercase hover:underline"
                                                    >
                                                        Hapus
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>

                    <Pagination
                        links={codes.links}
                        lastPage={codes.last_page}
                    />
                </section>
            </div>

            <ConfirmDialog
                open={pendingDelete !== null}
                onOpenChange={(open) => !open && setPendingDelete(null)}
                title="Hapus kode voucher?"
                description={
                    pendingDelete
                        ? `Kode ${pendingDelete.code} akan dihapus dan tidak bisa dipakai lagi.`
                        : undefined
                }
                confirmLabel="Hapus"
                destructive
                onConfirm={() => {
                    if (!pendingDelete) {
                        return;
                    }

                    router.delete(
                        destroyCode({
                            batch: batch.id,
                            voucher: pendingDelete.id,
                        }).url,
                        { preserveScroll: true },
                    );
                }}
            />

            <ConfirmDialog
                open={confirmBatchDelete}
                onOpenChange={setConfirmBatchDelete}
                title="Hapus batch voucher?"
                description={`Batch "${batch.name}" beserta ${batch.total_count} kodenya akan dihapus permanen.`}
                confirmLabel="Hapus"
                destructive
                onConfirm={() => router.delete(destroy(batch.id).url)}
            />
        </>
    );
}

AdminVoucherShow.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Voucher', href: vouchersRoute() },
    ],
};
