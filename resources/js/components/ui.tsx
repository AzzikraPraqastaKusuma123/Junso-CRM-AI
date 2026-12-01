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
                    className={`min-w-9 rounded-lg border px-3 py-1.5 text-center text-xs font-medium transition-colors ${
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
            className={`rounded-xl border border-border-subtle bg-surface p-4 shadow-[0_1px_2px_rgba(19,58,46,0.04)] sm:p-5 ${className}`}
        >
            <div className="mb-4 flex flex-wrap items-start justify-between gap-3 border-b border-border-subtle pb-3.5">
                <div className="min-w-0">
                    <h2 className="text-sm font-semibold tracking-[-0.01em] text-text-primary">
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
