import { usePage } from '@inertiajs/react';
import type { StoreSharedProps } from '@/types/shop';

/**
 * Wordmark brand (nama dari Pengaturan → Branding). Menggantikan logo
 * bawaan starter kit Laravel.
 */
export default function AppLogo() {
    const brand = usePage<StoreSharedProps>().props.store.name;

    return (
        <span className="truncate font-display text-lg font-semibold tracking-[0.08em] text-navy uppercase">
            {brand}
        </span>
    );
}
