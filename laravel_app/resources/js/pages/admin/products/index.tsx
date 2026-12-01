import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    create,
    destroy,
    edit,
} from '@/actions/App/Http/Controllers/Admin/ProductController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { formatRupiah } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { index as productsRoute } from '@/routes/admin/products';
import type { AdminProductsIndexProps } from '@/types/admin';

export default function AdminProductsIndex() {
    const { products } = usePage<AdminProductsIndexProps>().props;

    const [pendingDelete, setPendingDelete] = useState<{
        id: number;
        name: string;
    } | null>(null);

    const confirmDelete = () => {
        if (!pendingDelete) return;
        router.delete(destroy(pendingDelete.id).url, { preserveScroll: true });
    };

    return (
        <>
            <Head title="Produk" />

            <div className="flex flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex items-center justify-between">
                    <h1 className="font-display text-2xl font-medium text-navy">
                        Produk
                    </h1>
                    <Button asChild>
                        <Link href={create().url}>+ Produk Baru</Link>
                    </Button>
                </div>

                <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Nama</th>
                                <th className="px-4 py-3">Kategori</th>
                                <th className="px-4 py-3 text-right">Harga</th>
                                <th className="px-4 py-3 text-right">Stok</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {products.data.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={6}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada produk.
                                    </td>
                                </tr>
                            ) : (
                                products.data.map((product) => (
                                    <tr
                                        key={product.id}
                                        className="hover:bg-surface-muted"
                                    >
                                        <td className="px-4 py-3 font-medium text-text-primary">
                                            {product.name}
                                            {product.image_count === 0 && (
                                                <span className="ml-2 text-[10px] text-amber-700">
                                                    (tanpa foto)
                                                </span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {product.category ?? '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right text-text-primary">
                                            {product.price !== null
                                                ? formatRupiah(product.price)
                                                : '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right text-text-primary">
                                            {product.stock}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block px-2 py-1 text-[10px] font-medium uppercase ${
                                                    product.is_active
                                                        ? 'bg-green-100 text-green-800'
                                                        : 'bg-neutral-200 text-neutral-600'
                                                }`}
                                            >
                                                {product.is_active
                                                    ? 'Aktif'
                                                    : 'Nonaktif'}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap">
                                            <Link
                                                href={edit(product.id).url}
                                                className="text-[12px] font-medium tracking-[0.1em] text-navy uppercase hover:underline"
                                            >
                                                Ubah
                                            </Link>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setPendingDelete({
                                                        id: product.id,
                                                        name: product.name,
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

                <Pagination
                    links={products.links}
                    lastPage={products.last_page}
                />
            </div>

            <ConfirmDialog
                open={pendingDelete !== null}
                onOpenChange={(open) => !open && setPendingDelete(null)}
                title="Hapus produk?"
                description={
                    pendingDelete
                        ? `Produk "${pendingDelete.name}" akan dihapus permanen. Tindakan ini tidak bisa dibatalkan.`
                        : undefined
                }
                confirmLabel="Hapus"
                destructive
                onConfirm={confirmDelete}
            />
        </>
    );
}

AdminProductsIndex.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Produk', href: productsRoute() },
    ],
};
