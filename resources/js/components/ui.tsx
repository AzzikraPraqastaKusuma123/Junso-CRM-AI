import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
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
                            ? 'border-navy bg-navy text-white'
                            : 'border-border-subtle bg-surface text-text-muted hover:border-navy hover:text-navy'
                    } ${!link.url ? 'pointer-events-none opacity-40' : ''}`}
                    dangerouslySetInnerHTML={{ __html: link.label }}
                />
            ))}
        </div>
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
        <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
            <div className="min-w-0">
                {backHref && (
                    <Link
                        href={backHref}
                        className="mb-1.5 inline-flex items-center gap-1 text-xs font-medium text-text-muted hover:text-navy"
                    >
                        ← {backLabel || 'Kembali'}
                    </Link>
                )}
                {context && (
                    <p className="text-xs font-semibold text-navy">{context}</p>
                )}
                <h1 className="text-xl font-bold tracking-tight text-text-primary sm:text-2xl">
                    {title}
                </h1>
                {description && (
                    <p className="mt-1 max-w-2xl text-xs leading-relaxed text-text-muted sm:text-sm">
                        {description}
                    </p>
                )}
            </div>
            {actions && (
                <div className="flex shrink-0 flex-wrap items-center gap-2">
                    {actions}
                </div>
            )}
        </div>
    );
}

export type WorkflowStepItem = {
    step: number;
    title: string;
    hint: string;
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
    heading: string;
    steps: WorkflowStepItem[];
}) {
    const toneRing = (tone: WorkflowStepItem['tone']) => {
        switch (tone) {
            case 'teal':
                return 'bg-teal-50 text-teal-800 border-teal-200';
            case 'amber':
                return 'bg-amber-50 text-amber-800 border-amber-200';
            case 'slate':
                return 'bg-slate-100 text-slate-800 border-slate-200';
            default:
                return 'bg-indigo-50 text-navy border-indigo-200';
        }
    };

    const gridCols =
        steps.length >= 4
            ? 'sm:grid-cols-2 xl:grid-cols-4'
            : 'sm:grid-cols-3';

    return (
        <section className="rounded-2xl border border-border-subtle bg-surface p-4 shadow-[0_1px_3px_rgba(17,24,39,0.03)]">
            <p className="mb-3 text-xs font-semibold text-text-muted">
                {heading}
            </p>
            <div className={`grid gap-2.5 ${gridCols}`}>
                {steps.map((item) => {
                    const inner = (
                        <div className="flex h-full items-start justify-between gap-2.5 rounded-xl border border-border-subtle bg-surface-muted/40 p-3 transition-colors hover:border-navy/40 hover:bg-surface">
                            <div className="flex min-w-0 items-start gap-2.5">
                                <span
                                    className={`flex h-6 w-6 shrink-0 items-center justify-center rounded-full border text-[11px] font-bold ${toneRing(item.tone)}`}
                                >
                                    {item.step}
                                </span>
                                <div className="min-w-0">
                                    <p className="text-xs font-bold text-text-primary">
                                        {item.title}
                                    </p>
                                    <p className="mt-0.5 text-[11px] leading-snug text-text-muted">
                                        {item.hint}
                                    </p>
                                    {typeof item.count === 'number' &&
                                        item.countLabel && (
                                            <span
                                                className={`tabular-nums mt-1.5 inline-block rounded-md border px-2 py-0.5 text-[10px] font-semibold ${toneRing(item.tone)}`}
                                            >
                                                {item.count} {item.countLabel}
                                            </span>
                                        )}
                                </div>
                            </div>
                            <ArrowRight className="mt-0.5 h-3.5 w-3.5 shrink-0 text-text-muted" />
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
                            <Link key={item.step} href={item.href} className="h-full">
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
            className={`rounded-2xl border border-border-subtle bg-surface p-4 shadow-[0_1px_3px_rgba(17,24,39,0.03)] sm:p-5 ${className}`}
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
