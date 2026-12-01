import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { useCartUi } from '@/components/store/cart-ui';
import ProductGallery from '@/components/store/product-gallery';
import QtyInput from '@/components/store/qty-input';
import { StoreButton } from '@/components/store/store-button';
import { useIsAdmin } from '@/hooks/use-is-admin';
import { formatRupiah } from '@/lib/format';
import { cn } from '@/lib/utils';
import { shop } from '@/routes';
import { store } from '@/routes/cart/items';
import type { ShopProductDetail } from '@/types/shop';

const container = 'mx-auto w-full max-w-7xl px-4 md:px-6 lg:px-12';

export default function ProductDetail({
    product,
}: {
    product: ShopProductDetail;
}) {
    const defaultVariant =
        product.variants.find((variant) => variant.is_default) ??
        product.variants[0];

    const { openCart } = useCartUi();
    const isAdmin = useIsAdmin();
    const [selectedVariantId, setSelectedVariantId] = useState(
        defaultVariant.id,
    );
    const [qty, setQty] = useState(1);
    const [adding, setAdding] = useState(false);

    const variant =
        product.variants.find((item) => item.id === selectedVariantId) ??
        defaultVariant;
    const inStock = variant.stock > 0;

    const benefits =
        product.tagline
            ?.split('•')
            .map((part) => part.trim())
            .filter(Boolean) ?? [];

    const addToCart = () => {
        router.post(
            store().url,
            { product_variant_id: variant.id, qty },
            {
                preserveScroll: true,
                onStart: () => setAdding(true),
                onFinish: () => setAdding(false),
                onSuccess: () => {
                    setQty(1);
                    openCart();
                },
            },
        );
    };

    return (
        <>
            <Head title={product.name}>
                <meta
                    name="description"
                    content={product.short_description ?? product.name}
                />
            </Head>

            <section className={`${container} py-12 md:py-16`}>
                <Link
                    href={shop()}
                    className="text-[12px] font-medium tracking-[0.14em] text-text-muted uppercase transition-colors hover:text-navy"
                >
                    ← Kembali ke Shop
                </Link>

                <div className="mt-8 grid gap-12 lg:grid-cols-2">
                    {/* Galeri */}
                    <ProductGallery
                        images={product.images}
                        alt={product.name}
                    />

                    {/* Info produk */}
                    <div>
                        {product.category && (
                            <p className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                                {product.category.name}
                            </p>
                        )}
                        <h1 className="mt-3 font-sans text-4xl font-medium tracking-wide text-navy uppercase md:text-5xl">
                            {product.name}
                        </h1>
                        {variant.name && (
                            <p className="mt-2 text-sm text-text-muted">
                                {variant.name}
                            </p>
                        )}

                        {/* Harga besar serif (design-system §2) */}
                        <p className="mt-6 text-4xl font-medium text-navy">
                            {formatRupiah(variant.price)}
                        </p>

                        {benefits.length > 0 && (
                            <ul className="mt-8 divide-y divide-border-subtle border-y border-border-subtle">
                                {benefits.map((benefit) => (
                                    <li
                                        key={benefit}
                                        className="py-3 text-[12px] font-medium tracking-[0.14em] text-text-primary uppercase"
                                    >
                                        {benefit}
                                    </li>
                                ))}
                            </ul>
                        )}

                        {product.short_description && (
                            <p className="mt-6 text-base leading-relaxed text-text-muted">
                                {product.short_description}
                            </p>
                        )}

                        {/* Pemilih varian — Junso 1 varian/produk, selector
                            tampil hanya bila multi-varian (reusability) */}
                        {product.variants.length > 1 && (
                            <div className="mt-8">
                                <p className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                                    Varian
                                </p>
                                <div className="mt-3 flex flex-wrap gap-2">
                                    {product.variants.map((item) => (
                                        <button
                                            key={item.id}
                                            type="button"
                                            onClick={() => {
                                                setSelectedVariantId(item.id);
                                                setQty(1);
                                            }}
                                            className={cn(
                                                'border px-4 py-2 text-[11px] font-medium tracking-[0.14em] uppercase transition-colors',
                                                item.id === selectedVariantId
                                                    ? 'border-navy bg-navy text-white'
                                                    : 'border-border-subtle text-text-muted hover:border-navy hover:text-navy',
                                            )}
                                        >
                                            {item.name ?? `Varian ${item.id}`}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        {isAdmin ? (
                            <p className="mt-8 border border-border-subtle bg-surface-muted px-4 py-3 text-[12px] font-medium tracking-[0.12em] text-text-muted uppercase">
                                Mode admin: belanja dinonaktifkan
                            </p>
                        ) : (
                            <>
                                <div className="mt-8 flex flex-col gap-3 sm:flex-row">
                                    <QtyInput
                                        value={qty}
                                        onChange={setQty}
                                        max={Math.max(variant.stock, 1)}
                                    />
                                    <StoreButton
                                        onClick={addToCart}
                                        disabled={!inStock || adding}
                                        className="flex-1"
                                    >
                                        {inStock
                                            ? adding
                                                ? 'Menambahkan…'
                                                : 'Tambah ke Keranjang'
                                            : 'Stok Habis'}
                                    </StoreButton>
                                </div>
                                {!inStock && (
                                    <p className="mt-3 text-sm text-text-muted">
                                        Produk ini sedang tidak tersedia.
                                        Silakan cek kembali beberapa hari lagi.
                                    </p>
                                )}
                            </>
                        )}

                        {product.description_paragraphs.length > 0 && (
                            <div className="mt-12">
                                <p className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                                    Detail Produk
                                </p>
                                <div className="mt-4 space-y-4 text-base leading-relaxed text-text-muted">
                                    {product.description_paragraphs.map(
                                        (paragraph, index) => (
                                            <p key={index}>{paragraph}</p>
                                        ),
                                    )}
                                </div>
                            </div>
                        )}

                        {product.how_to_use && (
                            <div className="mt-10">
                                <p className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                                    Cara Pemakaian
                                </p>
                                <div className="mt-4 space-y-4 text-base leading-relaxed whitespace-pre-line text-text-muted">
                                    {product.how_to_use}
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </section>
        </>
    );
}
