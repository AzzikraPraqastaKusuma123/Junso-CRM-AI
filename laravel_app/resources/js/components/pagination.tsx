import { Link } from '@inertiajs/react';
import { cn } from '@/lib/utils';
import type { PaginatorLink } from '@/types';

type PaginationProps = {
    links: PaginatorLink[];
    lastPage: number;
    className?: string;
};

/**
 * Navigasi halaman seragam untuk paginator Laravel — dipakai semua daftar
 * (toko & admin). Tidak merender apa pun bila hanya ada satu halaman.
 *
 * Label tombol ("&laquo; Previous", "1", dst.) berasal dari paginator framework
 * (bukan input pengguna), jadi aman dirender lewat dangerouslySetInnerHTML.
 */
export function Pagination({ links, lastPage, className }: PaginationProps) {
    if (lastPage <= 1) {
        return null;
    }

    return (
        <div className={cn('flex flex-wrap gap-1', className)}>
            {links.map((link, index) => (
                <Link
                    key={index}
                    href={link.url ?? '#'}
                    preserveScroll
                    className={cn(
                        'min-w-9 border px-3 py-1.5 text-center text-sm',
                        link.active
                            ? 'border-navy bg-navy text-white'
                            : 'border-border-subtle text-text-muted hover:border-navy',
                        !link.url && 'pointer-events-none opacity-40',
                    )}
                    dangerouslySetInnerHTML={{ __html: link.label }}
                />
            ))}
        </div>
    );
}
