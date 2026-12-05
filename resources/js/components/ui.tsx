import { Link } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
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
        <nav
            aria-label="Navigasi halaman"
            className="flex flex-wrap items-center gap-1 pt-3"
        >
            {links.map((link, index) => (
                <Link
                    key={index}
                    href={link.url ?? '#'}
                    preserveScroll
                    aria-current={link.active ? 'page' : undefined}
                    className={`inline-flex h-8 min-w-8 items-center justify-center rounded-lg border px-2.5 text-xs font-medium tabular-nums transition-colors ${
                        link.active
                            ? 'border-navy bg-navy text-white shadow-xs'
                            : 'border-border-subtle bg-surface text-text-muted hover:bg-surface-muted hover:text-text-primary'
                    } ${!link.url ? 'pointer-events-none opacity-40' : ''}`}
                    dangerouslySetInnerHTML={{ __html: link.label }}
                />
            ))}
        </nav>
    );
}

export function PageHeader({
    context,
    title,
    description,
    actions,
    backHref,
    backLabel,
}: {
    context?: string;
    title: string;
    description?: string;
    actions?: React.ReactNode;
    backHref?: string;
    backLabel?: string;
}) {
    return (
        <div className="flex flex-col justify-between gap-3 pb-1 lg:flex-row lg:items-end">
            <div className="min-w-0">
                {backHref && (
                    <Link
                        href={backHref}
                        className="mb-2 inline-flex items-center gap-1 text-xs font-medium text-text-muted transition-colors hover:text-navy"
                    >
                        <ChevronLeft className="h-3.5 w-3.5" />
                        {backLabel || 'Kembali'}
                    </Link>
                )}
                {context && (
                    <p className="mb-1 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">
                        {context}
                    </p>
                )}
                <h1 className="text-xl font-semibold tracking-tight text-text-primary sm:text-[22px]">
                    {title}
                </h1>
                {description && (
                    <p className="mt-1 max-w-2xl text-[13px] leading-relaxed text-text-muted">
                        {description}
                    </p>
                )}
            </div>
            {actions && (
                // HP: satu baris geser (tidak bertumpuk); desktop: rata kanan.
                <div className="no-scrollbar -mx-3 flex shrink-0 items-center gap-2 overflow-x-auto px-3 pb-0.5 *:shrink-0 sm:mx-0 sm:flex-wrap sm:overflow-visible lg:justify-end sm:px-0 sm:pb-0">
                    {actions}
                </div>
            )}
        </div>
    );
}

export type WorkflowStepItem = {
    step: number;
    title: string;
    hint?: string;
    count?: number;
    countLabel?: string;
    href?: string;
    onClick?: () => void;
    tone?: 'indigo' | 'teal' | 'amber' | 'slate';
};

export function WorkflowStepsBar({
    heading,
    steps,
}: {
    heading?: string;
    steps: WorkflowStepItem[];
}) {
    // Satu bahasa visual untuk semua langkah: nomor navy di atas latar netral.
    // `tone` tetap diterima agar halaman lama tidak perlu diubah.
    const gridCols =
        steps.length >= 4
            ? 'grid-cols-2 lg:grid-cols-4'
            : 'grid-cols-1 sm:grid-cols-3';

    return (
        <section className="rounded-2xl border border-border-subtle bg-surface p-1.5 shadow-xs">
            {heading && (
                <p className="px-2 pt-1 pb-1.5 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">
                    {heading}
                </p>
            )}
            <div className={`grid gap-1.5 ${gridCols}`}>
                {steps.map((item) => {
                    const interactive = !!(item.onClick || item.href);
                    const inner = (
                        <div
                            className={`group flex h-full items-center justify-between gap-2 rounded-lg px-3 py-2.5 transition-colors ${
                                interactive ? 'hover:bg-surface-muted' : ''
                            }`}
                        >
                            <div className="flex min-w-0 items-center gap-2.5">
                                <span className="flex h-6 w-6 shrink-0 items-center justify-center rounded-md bg-navy/[0.07] text-[11px] font-semibold text-navy tabular-nums">
                                    {item.step}
                                </span>
                                <div className="min-w-0">
                                    <p className="truncate text-[13px] font-semibold text-text-primary">
                                        {item.title}
                                    </p>
                                    {typeof item.count === 'number' &&
                                        item.countLabel && (
                                            <p className="text-xs text-text-muted tabular-nums">
                                                {item.count} {item.countLabel}
                                            </p>
                                        )}
                                </div>
                            </div>
                            {interactive && (
                                <ChevronRight className="h-4 w-4 shrink-0 text-text-muted transition-transform group-hover:translate-x-0.5" />
                            )}
                        </div>
                    );

                    if (item.onClick) {
                        return (
                            <button
                                key={item.step}
                                type="button"
                                onClick={item.onClick}
                                className="h-full text-left"
                            >
                                {inner}
                            </button>
                        );
                    }

                    if (item.href) {
                        return (
                            <Link
                                key={item.step}
                                href={item.href}
                                className="h-full"
                            >
                                {inner}
                            </Link>
                        );
                    }

                    return (
                        <div key={item.step} className="h-full">
                            {inner}
                        </div>
                    );
                })}
            </div>
        </section>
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
            className={`min-w-0 rounded-2xl border border-border-subtle bg-surface p-4 shadow-xs sm:p-5 ${className}`}
        >
            <div className="mb-4 flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <h2 className="text-[15px] font-semibold text-text-primary">
                        {title}
                    </h2>
                    {subtitle && (
                        <p className="mt-0.5 text-[13px] text-text-muted">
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

/**
 * Kelas tombol bersama. Satu tinggi (36px), satu radius, satu bobot huruf,
 * supaya tombol di semua halaman terasa dari sistem yang sama.
 */
const btnBase =
    'inline-flex h-9 items-center justify-center gap-1.5 rounded-lg px-3.5 text-[13px] font-medium whitespace-nowrap transition-colors disabled:pointer-events-none disabled:opacity-55 [&_svg]:h-4 [&_svg]:w-4 [&_svg]:shrink-0';

export const btn = {
    primary: `${btnBase} bg-navy text-white shadow-xs hover:bg-navy-hover`,
    secondary: `${btnBase} border border-border-subtle bg-surface text-text-primary shadow-xs hover:bg-surface-muted`,
    ghost: `${btnBase} text-text-muted hover:bg-surface-muted hover:text-text-primary`,
    danger: `${btnBase} border border-red-200 bg-surface text-red-700 shadow-xs hover:bg-red-50`,
} as const;
