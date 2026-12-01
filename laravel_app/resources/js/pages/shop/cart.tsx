import { Head, Link, usePage } from '@inertiajs/react';
import CartLineItem from '@/components/store/cart-line-item';
import PriceTag from '@/components/store/price-tag';
import SectionHeader from '@/components/store/section-header';
import { StoreButtonLink } from '@/components/store/store-button';
import { checkout as checkoutRoute, shop } from '@/routes';
import type { StoreSharedProps } from '@/types/shop';

const container = 'mx-auto w-full max-w-7xl px-4 md:px-6 lg:px-12';

export default function Cart() {
    const { cart } = usePage<StoreSharedProps>().props;

    // Checkout wajib login (business-rules §3). Guest yang menekan ini akan
    // diarahkan login oleh middleware `auth`, lalu kembali ke checkout
    // (intended URL); cart ter-merge otomatis saat masuk.
    const checkoutHref = checkoutRoute().url;

    return (
        <>
            <Head title="Keranjang">
                <meta
                    name="description"
                    content="Keranjang belanja Anda di Junso."
                />
            </Head>

            <section className={`${container} py-16 md:py-20`}>
                <SectionHeader eyebrow="Keranjang" title="Keranjang Belanja" />

                {cart.items.length === 0 ? (
                    <div className="mt-16 border border-border-subtle py-20 text-center">
                        <p className="text-sm text-text-muted">
                            Keranjang Anda masih kosong.
                        </p>
                        <div className="mt-6">
                            <StoreButtonLink href={shop()}>
                                Mulai Belanja
                            </StoreButtonLink>
                        </div>
                    </div>
                ) : (
                    <div className="mt-12 grid gap-12 lg:grid-cols-3">
                        <div className="divide-y divide-border-subtle border-y border-border-subtle lg:col-span-2">
                            {cart.items.map((item) => (
                                <CartLineItem
                                    key={item.variant_id}
                                    item={item}
                                />
                            ))}
                        </div>

                        <div className="h-fit border border-border-subtle p-6">
                            <p className="text-[12px] font-medium tracking-[0.18em] text-navy uppercase">
                                Ringkasan
                            </p>
                            <div className="mt-5 flex items-center justify-between border-t border-border-subtle pt-5">
                                <span className="text-sm text-text-muted">
                                    Subtotal ({cart.count} item)
                                </span>
                                <PriceTag
                                    price={cart.subtotal}
                                    className="text-base"
                                />
                            </div>
                            <p className="mt-2 text-xs text-text-muted">
                                Ongkos kirim dan diskon member (jika ada)
                                dihitung saat checkout.
                            </p>
                            <StoreButtonLink
                                href={checkoutHref}
                                className="mt-6 w-full"
                            >
                                Checkout
                            </StoreButtonLink>
                            <Link
                                href={shop()}
                                className="mt-4 block text-center text-[12px] font-medium tracking-[0.14em] text-navy uppercase underline-offset-4 hover:underline"
                            >
                                Lanjut Belanja →
                            </Link>
                        </div>
                    </div>
                )}
            </section>
        </>
    );
}
