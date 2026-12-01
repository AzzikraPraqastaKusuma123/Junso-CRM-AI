import { usePage } from '@inertiajs/react';
import type { StoreSharedProps } from '@/types/shop';

/** True bila user yang login adalah admin (untuk menyembunyikan aksi belanja). */
export function useIsAdmin(): boolean {
    return Boolean(usePage<StoreSharedProps>().props.auth.user?.is_admin);
}
