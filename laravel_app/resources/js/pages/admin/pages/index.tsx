import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    create,
    destroy,
    edit,
} from '@/actions/App/Http/Controllers/Admin/PageController';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes/admin';
import { index as pagesRoute } from '@/routes/admin/pages';
import type { AdminPagesIndexProps } from '@/types/admin';

export default function AdminPagesIndex() {
    const { pages } = usePage<AdminPagesIndexProps>().props;

    const [pendingDelete, setPendingDelete] = useState<{
        id: number;
        title: string;
    } | null>(null);

    const confirmDelete = () => {
        if (!pendingDelete) return;
        router.delete(destroy(pendingDelete.id).url, { preserveScroll: true });
    };

    return (
        <>
            <Head title="Halaman" />

            <div className="flex flex-1 flex-col gap-5 p-4 md:p-6">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="font-display text-2xl font-medium text-navy">
                            Halaman Statis
                        </h1>
                        <p className="mt-1 text-sm text-text-muted">
                            Halaman dengan URL kustom (mis.{' '}
                            <span className="font-mono">/kebijakan-kami</span>).
                            Tidak muncul di navigasi. Bagikan tautannya
                            langsung.
                        </p>
                    </div>
                    <Button asChild>
                        <Link href={create().url}>+ Halaman Baru</Link>
                    </Button>
                </div>

                <div className="overflow-x-auto rounded-xl border border-border-subtle bg-surface">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-border-subtle text-[11px] tracking-[0.1em] text-text-muted uppercase">
                            <tr>
                                <th className="px-4 py-3">Judul</th>
                                <th className="px-4 py-3">URL</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3">Diperbarui</th>
                                <th className="px-4 py-3" />
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-border-subtle">
                            {pages.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={5}
                                        className="px-4 py-10 text-center text-text-muted"
                                    >
                                        Belum ada halaman.
                                    </td>
                                </tr>
                            ) : (
                                pages.map((page) => (
                                    <tr
                                        key={page.id}
                                        className="hover:bg-surface-muted"
                                    >
                                        <td className="px-4 py-3 font-medium text-text-primary">
                                            {page.title}
                                        </td>
                                        <td className="px-4 py-3">
                                            <a
                                                href={`/${page.slug}`}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="font-mono text-text-muted hover:text-navy hover:underline"
                                            >
                                                /{page.slug}
                                            </a>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span
                                                className={`inline-block px-2 py-1 text-[10px] font-medium uppercase ${
                                                    page.is_active
                                                        ? 'bg-green-100 text-green-800'
                                                        : 'bg-neutral-200 text-neutral-600'
                                                }`}
                                            >
                                                {page.is_active
                                                    ? 'Aktif'
                                                    : 'Nonaktif'}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-text-muted">
                                            {page.updated_at ?? '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap">
                                            <Link
                                                href={edit(page.id).url}
                                                className="text-[12px] font-medium tracking-[0.1em] text-navy uppercase hover:underline"
                                            >
                                                Ubah
                                            </Link>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setPendingDelete({
                                                        id: page.id,
                                                        title: page.title,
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
                title="Hapus halaman?"
                description={
                    pendingDelete
                        ? `Halaman "${pendingDelete.title}" akan dihapus permanen. Tindakan ini tidak bisa dibatalkan.`
                        : undefined
                }
                confirmLabel="Hapus"
                destructive
                onConfirm={confirmDelete}
            />
        </>
    );
}

AdminPagesIndex.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Halaman', href: pagesRoute() },
    ],
};
