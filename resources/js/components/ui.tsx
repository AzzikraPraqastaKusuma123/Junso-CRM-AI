import { Link } from '@inertiajs/react';
import type { PaginatorLink } from '@/types';

export function Pagination({
    links,
    lastPage,
}: {
    links: PaginatorLink[];
    lastPage: number;
}) {
    if (lastPage <= 1) {
        return null;
    }

    return (
        <div className="flex flex-wrap gap-1.5 pt-3">
            {links.map((link, index) => (
                <Link
                    key={index}
                    href={link.url ?? '#'}
                    preserveScroll
                    className={`min-w-9 rounded-xl border px-3 py-1.5 text-center text-xs font-medium transition-colors ${
                        link.active
                            ? 'border-navy bg-navy text-white shadow-xs'
                            : 'border-border-subtle bg-surface text-text-muted hover:border-navy hover:text-navy'
                    } ${!link.url ? 'pointer-events-none opacity-40' : ''}`}
                    dangerouslySetInnerHTML={{ __html: link.label }}
                />
            ))}
        </div>
    );
}

export function SectionCard({
    title,
    subtitle,
    action,
    children,
    className = '',
}: {
    title: string;
    subtitle?: string;
    action?: React.ReactNode;
    children: React.ReactNode;
    className?: string;
}) {
    return (
        <section
            className={`rounded-2xl border border-border-subtle bg-surface p-4 shadow-[0_6px_24px_rgba(23,26,47,0.04)] sm:p-5 ${className}`}
        >
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-sm font-bold tracking-[-0.01em] text-text-primary sm:text-[15px]">
                        {title}
                    </h2>
                    {subtitle && (
                        <p className="mt-0.5 text-xs text-text-muted">
                            {subtitle}
                        </p>
                    )}
                </div>
                {action && <div className="shrink-0">{action}</div>}
            </div>
            {children}
        </section>
    );
}
