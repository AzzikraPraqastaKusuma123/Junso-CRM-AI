import { Link, router } from '@inertiajs/react';
import { X } from 'lucide-react';
import PriceTag from '@/components/store/price-tag';
import ProductPhoto from '@/components/store/product-photo';
import QtyInput from '@/components/store/qty-input';
import { destroy, update } from '@/routes/cart/items';
import { show } from '@/routes/products';
import type { ShopCartItem } from '@/types/shop';

/**
 * Satu baris item cart — dipakai di drawer maupun halaman cart.
 * Ubah qty & hapus langsung tersinkron ke server (business-rules §2).
 */
export default function CartLineItem({ item }: { item: ShopCartItem }) {
    const updateQty = (qty: number) => {
        router.patch(
            update(item.variant_id).url,
            { qty },
            { preserveScroll: true },
        );
    };

    const removeItem = () => {
        router.delete(destroy(item.variant_id).url, { preserveScroll: true });
    };

    return (
        <div className="flex gap-4 py-5">
            <Link
                href={show(item.slug)}
                className="block w-20 shrink-0"
                aria-label={item.product_name}
            >
                <div className="aspect-4/5 overflow-hidden bg-surface-muted">
                    <ProductPhoto image={item.image} alt={item.product_name} />
                </div>
            </Link>

            <div className="flex min-w-0 flex-1 flex-col">
                <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                        <Link
                            href={show(item.slug)}
                            className="block truncate font-display text-[15px] font-semibold tracking-wide text-navy uppercase"
                        >
                            {item.product_name}
                        </Link>
                        {item.variant_name && (
                            <p className="mt-0.5 text-xs text-text-muted">
                                {item.variant_name}
                            </p>
                        )}
                    </div>
                    <button
                        type="button"
                        onClick={removeItem}
                        aria-label={`Hapus ${item.product_name} dari keranjang`}
                        className="shrink-0 p-1 text-text-muted transition-colors hover:text-danger"
                    >
                        <X className="size-4" />
                    </button>
                </div>

                <div className="mt-auto flex items-end justify-between gap-2 pt-3">
                    <QtyInput
                        value={item.qty}
                        onChange={updateQty}
                        max={item.stock}
                        size="sm"
                    />
                    <PriceTag price={item.line_total} className="text-sm" />
                </div>

                {item.qty >= item.stock && (
                    <p className="mt-2 text-xs text-text-muted">
                        Stok tersisa {item.stock}
                    </p>
                )}
            </div>
        </div>
    );
}
