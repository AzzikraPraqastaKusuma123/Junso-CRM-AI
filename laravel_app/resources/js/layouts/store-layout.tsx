import { Link, usePage } from '@inertiajs/react';
import {
    ChevronLeft,
    Menu,
    MessageCircle,
    ShoppingBag,
    UserRound,
} from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import CartDrawer from '@/components/store/cart-drawer';
import { CartUiProvider, useCartUi } from '@/components/store/cart-ui';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { club, home, login, page, shop } from '@/routes';
import { orders } from '@/routes/account';
import { dashboard } from '@/routes/admin';
import type { StoreSharedProps } from '@/types/shop';

/**
 * Layout storefront publik: announcement bar, header, footer,
 * cart drawer, dan tombol WhatsApp CS mengambang (docs/prd.md).
 */
export default function StoreLayout({ children }: { children: ReactNode }) {
    return (
        <CartUiProvider>
            <StoreLayoutInner>{children}</StoreLayoutInner>
        </CartUiProvider>
    );
}

function StoreLayoutInner({ children }: { children: ReactNode }) {
    const { auth, store, cart } = usePage<StoreSharedProps>().props;
    const { openCart } = useCartUi();
    const [menuOpen, setMenuOpen] = useState(false);

    const navLink =
        'text-[12px] font-medium uppercase tracking-[0.14em] text-text-primary transition-colors hover:text-navy';

    const navItems = [
        { label: 'Beranda', href: home() },
        { label: 'Shop', href: shop() },
        { label: 'Club', href: club() },
    ];

    const isAdmin = Boolean(auth.user?.is_admin);

    // Tujuan tombol akun di header: tamu → masuk, admin → dashboard admin,
    // member biasa → halaman akun.
    const accountHref = !auth.user ? login() : isAdmin ? dashboard() : orders();
    const accountLabel = !auth.user ? 'Masuk' : isAdmin ? 'Admin' : 'Akun';

    return (
        <div className="flex min-h-screen flex-col bg-surface text-text-primary">
            {/* Admin bar — pintasan kembali ke dashboard saat admin melihat toko */}
            {isAdmin && (
                <div className="flex items-center justify-between gap-3 border-b border-white/15 bg-navy px-4 py-2 text-white">
                    <span className="flex items-center gap-2 text-[11px] font-medium tracking-[0.14em] uppercase">
                        <span className="inline-block size-2 rounded-full bg-white/70" />
                        Mode admin: Anda sedang melihat halaman depan
                    </span>
                    <Link
                        href={dashboard()}
                        className="flex items-center gap-1.5 border border-white/60 px-3 py-1 text-[11px] font-medium tracking-[0.12em] uppercase transition-colors hover:bg-white hover:text-navy"
                    >
                        <ChevronLeft className="size-3.5" />
                        Kembali ke Dashboard
                    </Link>
                </div>
            )}

            {/* Announcement bar — teks & on/off dari Pengaturan admin */}
            {store.announcement.enabled && store.announcement.text && (
                <div className="bg-navy py-2 text-center text-[11px] font-medium tracking-[0.18em] text-white uppercase">
                    {store.announcement.text}
                </div>
            )}

            <header className="sticky top-0 z-40 border-b border-border-subtle bg-surface">
                <div className="mx-auto flex h-16 w-full max-w-7xl items-center justify-between px-4 md:px-6 lg:px-12">
                    <Link href={home()} aria-label={`Beranda ${store.name}`}>
                        {store.logo ? (
                            <img
                                src={store.logo}
                                alt={store.name}
                                className="h-8 w-auto"
                            />
                        ) : (
                            <span className="font-display text-2xl font-semibold tracking-[0.08em] text-navy uppercase">
                                {store.name}
                            </span>
                        )}
                    </Link>
                    <nav className="flex items-center gap-5 md:gap-8">
                        {/* Link teks — desktop saja */}
                        <div className="hidden items-center gap-8 md:flex">
                            {navItems.map((item) => (
                                <Link
                                    key={item.label}
                                    href={item.href}
                                    className={navLink}
                                >
                                    {item.label}
                                </Link>
                            ))}
                        </div>

                        <Link
                            href={accountHref}
                            className="flex items-center gap-2 text-text-primary transition-colors hover:text-navy"
                            aria-label={accountLabel}
                        >
                            <UserRound className="size-5" strokeWidth={1.5} />
                            <span className="hidden text-[12px] font-medium tracking-[0.14em] uppercase sm:inline">
                                {accountLabel}
                            </span>
                        </Link>
                        {!isAdmin && (
                            <button
                                type="button"
                                onClick={openCart}
                                aria-label={`Buka keranjang (${cart.count} item)`}
                                className="relative text-text-primary transition-colors hover:text-navy"
                            >
                                <ShoppingBag
                                    className="size-5"
                                    strokeWidth={1.5}
                                />
                                {cart.count > 0 && (
                                    <span className="absolute -top-1.5 -right-2 flex size-4 items-center justify-center bg-navy text-[9px] font-semibold text-white">
                                        {cart.count > 9 ? '9+' : cart.count}
                                    </span>
                                )}
                            </button>
                        )}

                        {/* Hamburger — mobile saja */}
                        <button
                            type="button"
                            onClick={() => setMenuOpen(true)}
                            aria-label="Buka menu"
                            className="text-text-primary transition-colors hover:text-navy md:hidden"
                        >
                            <Menu className="size-6" strokeWidth={1.5} />
                        </button>
                    </nav>

                    {/* Menu mobile (slide dari kanan) */}
                    <Sheet open={menuOpen} onOpenChange={setMenuOpen}>
                        <SheetContent side="right" className="w-72 p-0">
                            <SheetHeader className="border-b border-border-subtle px-6 py-5">
                                <SheetTitle className="text-left font-display text-xl font-semibold tracking-[0.08em] text-navy uppercase">
                                    {store.name}
                                </SheetTitle>
                            </SheetHeader>
                            <div className="flex flex-col px-6 py-4">
                                {navItems.map((item) => (
                                    <Link
                                        key={item.label}
                                        href={item.href}
                                        onClick={() => setMenuOpen(false)}
                                        className="border-b border-border-subtle py-4 text-[13px] font-medium tracking-[0.14em] text-text-primary uppercase transition-colors hover:text-navy"
                                    >
                                        {item.label}
                                    </Link>
                                ))}
                                <Link
                                    href={accountHref}
                                    onClick={() => setMenuOpen(false)}
                                    className="py-4 text-[13px] font-medium tracking-[0.14em] text-text-primary uppercase transition-colors hover:text-navy"
                                >
                                    {!auth.user
                                        ? 'Masuk / Daftar'
                                        : isAdmin
                                          ? 'Dashboard Admin'
                                          : 'Akun Saya'}
                                </Link>
                            </div>
                        </SheetContent>
                    </Sheet>
                </div>
            </header>

            <main className="flex-1">{children}</main>

            <footer className="border-t border-border-subtle">
                <div className="mx-auto grid w-full max-w-7xl gap-12 px-4 py-16 md:grid-cols-3 md:px-6 lg:px-12">
                    <div>
                        {store.logo ? (
                            <img
                                src={store.logo}
                                alt={store.name}
                                className="h-9 w-auto"
                            />
                        ) : (
                            <span className="font-display text-2xl font-semibold tracking-[0.08em] text-navy uppercase">
                                {store.name}
                            </span>
                        )}
                        <p className="mt-4 max-w-xs text-sm leading-relaxed text-text-muted">
                            Skincare presisi untuk pria: formula klinis,
                            rutinitas sederhana, hasil yang terukur.
                        </p>
                    </div>
                    <div>
                        <p className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                            Kontak
                        </p>
                        <ul className="mt-4 space-y-2 text-sm">
                            <li>
                                <a
                                    href={`mailto:${store.contact_email}`}
                                    className="transition-colors hover:text-navy"
                                >
                                    {store.contact_email}
                                </a>
                            </li>
                            <li>
                                <a
                                    href={`https://wa.me/${store.whatsapp}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="transition-colors hover:text-navy"
                                >
                                    WhatsApp Customer Care
                                </a>
                            </li>
                        </ul>
                    </div>
                    <div>
                        <p className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                            Ikuti Kami
                        </p>
                        <ul className="mt-4 space-y-2 text-sm">
                            <li>
                                <a
                                    href={`https://instagram.com/${store.social.instagram}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="transition-colors hover:text-navy"
                                >
                                    Instagram @{store.social.instagram}
                                </a>
                            </li>
                            <li>
                                <a
                                    href={`https://tiktok.com/@${store.social.tiktok}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="transition-colors hover:text-navy"
                                >
                                    TikTok @{store.social.tiktok}
                                </a>
                            </li>
                            <li>
                                {store.social.facebook_url ? (
                                    <a
                                        href={store.social.facebook_url}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="transition-colors hover:text-navy"
                                    >
                                        Facebook {store.social.facebook}
                                    </a>
                                ) : (
                                    <span>
                                        Facebook {store.social.facebook}
                                    </span>
                                )}
                            </li>
                        </ul>
                    </div>
                </div>
                <div className="border-t border-border-subtle">
                    <div className="mx-auto flex w-full max-w-7xl flex-wrap gap-x-6 gap-y-2 px-4 py-5 text-[11px] font-medium tracking-[0.12em] text-text-muted uppercase md:px-6 lg:px-12">
                        <Link
                            href={page('tentang')}
                            className="transition-colors hover:text-navy"
                        >
                            Tentang
                        </Link>
                        <Link
                            href={page('kontak')}
                            className="transition-colors hover:text-navy"
                        >
                            Kontak
                        </Link>
                        <Link
                            href={page('pengiriman-pengembalian')}
                            className="transition-colors hover:text-navy"
                        >
                            Pengiriman & Pengembalian
                        </Link>
                        <Link
                            href={page('kebijakan-privasi')}
                            className="transition-colors hover:text-navy"
                        >
                            Kebijakan Privasi
                        </Link>
                        <Link
                            href={page('syarat-ketentuan')}
                            className="transition-colors hover:text-navy"
                        >
                            Syarat & Ketentuan
                        </Link>
                    </div>
                </div>
                <div className="border-t border-border-subtle py-6 text-center text-xs text-text-muted">
                    © {new Date().getFullYear()} {store.name} (PT Prima Indah
                    Esthera). Seluruh hak cipta.
                </div>
            </footer>

            <CartDrawer />

            {/* Tombol WhatsApp CS mengambang (prd §6) */}
            <a
                href={`https://wa.me/${store.whatsapp}`}
                target="_blank"
                rel="noreferrer"
                aria-label="Hubungi Customer Care via WhatsApp"
                className="fixed right-5 bottom-5 z-50 flex size-12 items-center justify-center bg-navy text-white shadow-lg transition-colors hover:bg-navy-hover"
            >
                <MessageCircle className="size-6" strokeWidth={1.5} />
            </a>
        </div>
    );
}
