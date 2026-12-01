import { Link } from '@inertiajs/react';
import type { ComponentProps, ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * Tombol primer storefront (design-system §5): persegi tajam, uppercase,
 * tracking lebar. Berbeda dari shadcn Button yang dipakai form & admin.
 */
const styles = {
    solid: 'bg-navy text-white hover:bg-navy-hover',
    outline: 'border border-navy text-navy hover:bg-navy hover:text-white',
    white: 'bg-white text-navy hover:bg-surface-muted',
} as const;

const base =
    'inline-flex items-center justify-center px-8 py-3 text-[12px] font-medium uppercase tracking-[0.12em] transition-colors disabled:pointer-events-none disabled:opacity-50';

type Variant = keyof typeof styles;

export function StoreButtonLink({
    variant = 'solid',
    className,
    children,
    ...props
}: ComponentProps<typeof Link> & { variant?: Variant; children: ReactNode }) {
    return (
        <Link {...props} className={cn(base, styles[variant], className)}>
            {children}
        </Link>
    );
}

export function StoreButton({
    variant = 'solid',
    className,
    type = 'button',
    ...props
}: ComponentProps<'button'> & { variant?: Variant }) {
    return (
        <button
            {...props}
            type={type}
            className={cn(base, styles[variant], className)}
        />
    );
}
