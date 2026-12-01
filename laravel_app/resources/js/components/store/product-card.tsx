import { Link, router } from '@inertiajs/react';
import { useCartUi } from '@/components/store/cart-ui';
import PriceTag from '@/components/store/price-tag';
import ProductPhoto from '@/components/store/product-photo';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { store } from '@/routes/cart/items';
import { show } from '@/routes/products';
import type { ShopProductCard } from '@/types/shop';

/**
 * Kartu produk storefront (design-system §5): foto 4:5 di latar abu,
 * nama serif uppercase navy, harga Inter 600. Tombol keranjang selalu
 * tampak di mobile, on-hover di desktop.
 */
export default function ProductCard({ product }: { product: ShopProductCard }) {
    const { openCart } = useCartUi();
    const isAdmin = useIsAdmin();

    const canAdd = product.in_stock && product.variant_id !== null;

    const addToCart = (event: React.MouseEvent) => {
        event.preventDefault();
        event.stopPropagation();

        if (product.variant_id === null) {
            return;
        }

        router.post(
            store().url,
            { product_variant_id: product.variant_id, qty: 1 },
            { preserveScroll: true, onSuccess: () => openCart() },
        );
    };

    return (
        <Link href={show(product.slug)} className="group block">
            <div className="relative aspect-4/5 overflow-hidden bg-surface-muted">
                <ProductPhoto image={product.image} alt={product.name} />
                {!isAdmin && (
                    <button
                        type="button"
                        onClick={addToCart}
                        disabled={!canAdd}
                        className="absolute inset-x-0 bottom-0 hidden bg-navy py-3 text-[11px] font-medium tracking-[0.12em] text-white uppercase transition-colors hover:bg-navy-hover disabled:opacity-60 md:block md:translate-y-full md:transition-transform md:duration-200 md:group-hover:translate-y-0"
                    >
                        {product.in_stock
                            ? 'Tambah ke Keranjang'
                            : 'Stok Habis'}
                    </button>
                )}
            </div>
            <div className="mt-4">
                {product.size_label && (
                    <p className="text-xs text-text-muted">
                        {product.size_label}
                    </p>
                )}
                <h3 className="mt-1 font-display text-[16px] font-semibold tracking-wide text-navy uppercase">
                    {product.name}
                </h3>
                <PriceTag
                    price={product.price}
                    className="mt-1 block text-sm"
                />
            </div>
            {!isAdmin && (
                <button
                    type="button"
                    onClick={addToCart}
                    disabled={!canAdd}
                    className="mt-3 w-full border border-navy py-2.5 text-[11px] font-medium tracking-[0.12em] text-navy uppercase transition-colors hover:bg-navy hover:text-white disabled:opacity-50 md:hidden"
                >
                    {product.in_stock ? 'Tambah ke Keranjang' : 'Stok Habis'}
                </button>
            )}
        </Link>
    );
}
