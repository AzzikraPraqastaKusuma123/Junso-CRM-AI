import { Link, usePage } from '@inertiajs/react';
import CartLineItem from '@/components/store/cart-line-item';
import { useCartUi } from '@/components/store/cart-ui';
import PriceTag from '@/components/store/price-tag';
import { StoreButtonLink } from '@/components/store/store-button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { cart as cartRoute, checkout as checkoutRoute, shop } from '@/routes';
import type { StoreSharedProps } from '@/types/shop';

/**
 * Cart drawer — panel geser dari kanan (prd §5: "drawer + halaman").
 */
export default function CartDrawer() {
    const { open, setOpen } = useCartUi();
    const { cart } = usePage<StoreSharedProps>().props;

    // Checkout wajib login (business-rules §3). Guest diarahkan login oleh
    // middleware `auth`, lalu kembali ke checkout (intended URL).
    const checkoutHref = checkoutRoute().url;

    return (
        <Sheet open={open} onOpenChange={setOpen}>
            <SheetContent
                side="right"
                className="flex w-full flex-col gap-0 p-0 sm:max-w-md"
            >
                <SheetHeader className="border-b border-border-subtle px-6 py-5">
                    <SheetTitle className="text-left text-[13px] font-medium tracking-[0.18em] text-navy uppercase">
                        Keranjang ({cart.count})
                    </SheetTitle>
                    <SheetDescription className="sr-only">
                        Daftar item di keranjang belanja Anda
                    </SheetDescription>
                </SheetHeader>

                {cart.items.length === 0 ? (
                    <div className="flex flex-1 flex-col items-center justify-center gap-4 px-6 text-center">
                        <p className="text-sm text-text-muted">
                            Keranjang Anda masih kosong.
                        </p>
                        <Link
                            href={shop()}
                            onClick={() => setOpen(false)}
                            className="text-[12px] font-medium tracking-[0.14em] text-navy uppercase underline-offset-4 hover:underline"
                        >
                            Mulai Belanja →
                        </Link>
                    </div>
                ) : (
                    <>
                        <div className="flex-1 divide-y divide-border-subtle overflow-y-auto px-6">
                            {cart.items.map((item) => (
                                <CartLineItem
                                    key={item.variant_id}
                                    item={item}
                                />
                            ))}
                        </div>

                        <div className="border-t border-border-subtle px-6 py-5">
                            <div className="flex items-center justify-between">
                                <span className="text-[12px] font-medium tracking-[0.14em] text-text-muted uppercase">
                                    Subtotal
                                </span>
                                <PriceTag
                                    price={cart.subtotal}
                                    className="text-base"
                                />
                            </div>
                            <p className="mt-1 text-xs text-text-muted">
                                Ongkos kirim dihitung saat checkout.
                            </p>
                            <div className="mt-4 flex flex-col gap-2">
                                <StoreButtonLink
                                    href={checkoutHref}
                                    onClick={() => setOpen(false)}
                                >
                                    Checkout
                                </StoreButtonLink>
                                <Link
                                    href={cartRoute()}
                                    onClick={() => setOpen(false)}
                                    className="inline-flex items-center justify-center border border-navy px-8 py-3 text-[12px] font-medium tracking-[0.12em] text-navy uppercase transition-colors hover:bg-navy hover:text-white"
                                >
                                    Lihat Keranjang
                                </Link>
                            </div>
                        </div>
                    </>
                )}
            </SheetContent>
        </Sheet>
    );
}
