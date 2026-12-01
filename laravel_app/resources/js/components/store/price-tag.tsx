import { formatRupiah } from '@/lib/format';
import { cn } from '@/lib/utils';

/**
 * Harga format "Rp 279.000". Diskon member Junso berlaku di tingkat subtotal
 * (bukan harga per-produk), jadi tidak ada harga coret di sini —
 * lihat MembershipService::discountFor (business-rules §6).
 */
export default function PriceTag({
    price,
    className,
}: {
    price: number;
    className?: string;
}) {
    return (
        <span className={cn('font-semibold text-text-primary', className)}>
            {formatRupiah(price)}
        </span>
    );
}
