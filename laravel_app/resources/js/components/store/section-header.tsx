import { cn } from '@/lib/utils';

/**
 * Pola heading section storefront (design-system §5):
 * eyebrow uppercase kecil + judul serif besar navy.
 */
export default function SectionHeader({
    eyebrow,
    title,
    align = 'left',
    className,
}: {
    eyebrow: string;
    title: string;
    align?: 'left' | 'center';
    className?: string;
}) {
    return (
        <div className={cn(align === 'center' && 'text-center', className)}>
            <p className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                {eyebrow}
            </p>
            <h2 className="mt-3 font-display text-4xl text-navy md:text-5xl">
                {title}
            </h2>
        </div>
    );
}
