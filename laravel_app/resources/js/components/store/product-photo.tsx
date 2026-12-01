import { usePage } from '@inertiajs/react';
import { cn } from '@/lib/utils';
import type { ShopImage, StoreSharedProps } from '@/types/shop';

/**
 * Foto produk di latar abu netral tanpa border (design-system §8).
 * Foto high-res dari klien menyusul — sementara tampil placeholder
 * wordmark serif di latar abu.
 */
export default function ProductPhoto({
    image,
    alt,
    className,
}: {
    image: ShopImage | null;
    alt: string;
    className?: string;
}) {
    const brand = usePage<StoreSharedProps>().props.store.name;

    if (image) {
        return (
            <img
                src={image.url}
                alt={image.alt ?? alt}
                className={cn('size-full object-cover', className)}
            />
        );
    }

    return (
        <div
            className={cn(
                'flex size-full flex-col items-center justify-center gap-2 bg-surface-muted',
                className,
            )}
        >
            <span className="font-display text-2xl font-semibold text-text-muted/50">
                {brand}
            </span>
            <span className="text-[10px] tracking-[0.18em] text-text-muted/70 uppercase">
                Foto segera hadir
            </span>
        </div>
    );
}
