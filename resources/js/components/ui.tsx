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
        <div className="flex flex-wrap gap-1 pt-2">
            {links.map((link, index) => (
                <Link
                    key={index}
                    href={link.url ?? '#'}
                    preserveScroll
                    className={`min-w-9 border px-3 py-1.5 text-center text-xs transition-colors ${
                        link.active
                            ? 'border-navy bg-navy text-white'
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
            className={`border border-border-subtle bg-surface p-5 ${className}`}
        >
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3 border-b border-border-subtle pb-3">
                <div>
                    <h2 className="text-[11px] font-semibold tracking-[0.18em] text-navy uppercase">
                        {title}
                    </h2>
                    {subtitle && (
                        <p className="mt-0.5 text-xs text-text-muted">
                            {subtitle}
                        </p>
                    )}
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}
