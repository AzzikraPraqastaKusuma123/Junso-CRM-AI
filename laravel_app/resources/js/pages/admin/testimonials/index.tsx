import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    create,
    destroy,
    edit,
} from '@/actions/App/Http/Controllers/Admin/TestimonialController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes/admin';
import { index as testimonialsRoute } from '@/routes/admin/testimonials';
import type { AdminTestimonialsIndexProps } from '@/types/admin';

export default function AdminTestimonialsIndex() {
    const { testimonials } = usePage<AdminTestimonialsIndexProps>().props;

    const [pendingDelete, setPendingDelete] = useState<{
        id: number;
        author: string;
    } | null>(null);

    const confirmDelete = () => {
        if (!pendingDelete) return;
        router.delete(destroy(pendingDelete.id).url, { preserveScroll: true });
    };

    return (
        <>
            <Head title="Testimoni" />

            <div className="flex flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="font-display text-2xl font-medium text-navy">
                            Testimoni
                        </h1>
                        <p className="mt-1 text-sm text-text-muted">
                            Testimoni before/after pelanggan. Tampil di home &
                            halaman Club. Bila lebih dari 3 yang aktif,
                            otomatis jadi slider.
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={create().url}>+ Testimoni Baru</Link>
                    </Button>
                </div>

                <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Nama</th>
                                <th className="px-4 py-3">Produk</th>
                                <th className="px-4 py-3">Foto</th>
                                <th className="px-4 py-3">Urutan</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Diperbarui</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {testimonials.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={7}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada testimoni.
                                    </td>
                                </tr>
                            ) : (
                                testimonials.map((item) => (
                                    <tr
                                        key={item.id}
                                        className="hover:bg-surface-muted"
                                    >
                                        <td className="px-4 py-3 font-medium text-text-primary">
                                            {item.author}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {item.product_caption ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block px-2 py-1 text-[10px] font-medium uppercase ${
                                                    item.has_photos
                                                        ? 'bg-green-100 text-green-800'
                                                        : 'bg-amber-100 text-amber-800'
                                                }`}
                                            >
                                                {item.has_photos
                                                    ? 'Lengkap'
                                                    : 'Belum ada'}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {item.sort_order}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block px-2 py-1 text-[10px] font-medium uppercase ${
                                                    item.is_active
                                                        ? 'bg-green-100 text-green-800'
                                                        : 'bg-neutral-200 text-neutral-600'
                                                }`}
                                            >
                                                {item.is_active
                                                    ? 'Aktif'
                                                    : 'Nonaktif'}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {item.updated_at ?? '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap">
                                            <Link
                                                href={edit(item.id).url}
                                                className="text-[12px] font-medium tracking-[0.1em] text-navy uppercase hover:underline"
                                            >
                                                Ubah
                                            </Link>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setPendingDelete({
                                                        id: item.id,
                                                        author: item.author,
                                                    })
                                                }
                                                className="ml-4 text-[12px] font-medium tracking-[0.1em] text-red-600 uppercase hover:underline"
                                            >
                                                Hapus
                                            </button>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </div>

            <ConfirmDialog
                open={pendingDelete !== null}
                onOpenChange={(open) => !open && setPendingDelete(null)}
                title="Hapus testimoni?"
                description={
                    pendingDelete
                        ? `Testimoni "${pendingDelete.author}" akan dihapus permanen. Tindakan ini tidak bisa dibatalkan.`
                        : undefined
                }
                confirmLabel="Hapus"
                destructive
                onConfirm={confirmDelete}
            />
        </>
    );
}

AdminTestimonialsIndex.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Testimoni', href: testimonialsRoute() },
    ],
};
