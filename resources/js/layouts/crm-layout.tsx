import { Link, router, usePage } from '@inertiajs/react';
import {
    Activity,
    Boxes,
    LayoutDashboard,
    LogOut,
    Menu,
    Radio,
    Settings,
    ShoppingBag,
    Users,
    X,
} from 'lucide-react';
import { useState } from 'react';
import type { SharedProps } from '@/types';

type NavItem = {
    label: string;
    href: string;
    icon: React.ComponentType<{ className?: string }>;
    badge?: number;
};

export default function CrmLayout({
    children,
}: {
    children: React.ReactNode;
}) {
    const { url, props } = usePage<SharedProps>();
    const [mobileOpen, setMobileOpen] = useState(false);

    const navItems: NavItem[] = [
        { label: 'Ringkasan', href: '/', icon: LayoutDashboard },
        {
            label: 'Kanal Jualan',
            href: '/channels',
            icon: Radio,
            badge: props.navStats?.connectedChannels,
        },
        { label: 'Inventori & SKU', href: '/inventory', icon: Boxes },
        {
            label: 'Pesanan Lintas Kanal',
            href: '/orders',
            icon: ShoppingBag,
            badge: props.navStats?.readyToShip,
        },
        { label: 'Pelanggan & AI', href: '/customers', icon: Users },
        { label: 'Log Sinkronisasi', href: '/sync-logs', icon: Activity },
        { label: 'Pengaturan', href: '/settings', icon: Settings },
    ];

    const isActive = (href: string): boolean => {
        if (href === '/') {
            return url === '/';
        }

        return url.startsWith(href);
    };

    const navContent = (
        <div className="flex h-full flex-col justify-between">
            <div>
                <div className="border-b border-white/10 px-5 py-6">
                    <Link href="/" className="block">
                        <p className="font-display text-2xl font-semibold tracking-[0.2em] text-white uppercase">
                            JUNSO
                        </p>
                        <p className="mt-1 text-[10px] tracking-[0.22em] text-white/60 uppercase">
                            Omnichannel CRM & AI
                        </p>
                    </Link>
                </div>

                <nav className="space-y-1 p-3">
                    {navItems.map((item) => {
                        const Icon = item.icon;
                        const active = isActive(item.href);

                        return (
                            <Link
                                key={item.href}
                                href={item.href}
                                onClick={() => setMobileOpen(false)}
                                className={`flex items-center justify-between px-3 py-2.5 text-xs font-medium tracking-[0.06em] transition-colors ${
                                    active
                                        ? 'bg-white text-navy'
                                        : 'text-white/75 hover:bg-white/10 hover:text-white'
                                }`}
                            >
                                <span className="flex items-center gap-3">
                                    <Icon className="h-4 w-4 shrink-0" />
                                    {item.label}
                                </span>
                                {typeof item.badge === 'number' &&
                                    item.badge > 0 && (
                                        <span
                                            className={`px-1.5 py-0.5 text-[10px] font-semibold ${
                                                active
                                                    ? 'bg-navy text-white'
                                                    : 'bg-white/15 text-white'
                                            }`}
                                        >
                                            {item.badge}
                                        </span>
                                    )}
                            </Link>
                        );
                    })}
                </nav>
            </div>

            <div className="border-t border-white/10 p-4">
                {props.auth.user && (
                    <div className="mb-3">
                        <p className="truncate text-xs font-medium text-white">
                            {props.auth.user.name}
                        </p>
                        <p className="truncate text-[11px] text-white/60">
                            {props.auth.user.email}
                        </p>
                    </div>
                )}
                <button
                    type="button"
                    onClick={() => router.post('/logout')}
                    className="flex w-full items-center justify-center gap-2 border border-white/20 px-3 py-2 text-[11px] font-medium tracking-[0.14em] text-white/90 uppercase transition-colors hover:bg-white/10"
                >
                    <LogOut className="h-3.5 w-3.5" />
                    Keluar
                </button>
            </div>
        </div>
    );

    return (
        <div className="flex min-h-screen bg-surface-muted text-text-primary">
            <aside className="hidden w-64 shrink-0 bg-navy lg:block">
                <div className="sticky top-0 h-screen">{navContent}</div>
            </aside>

            {mobileOpen && (
                <div className="fixed inset-0 z-50 flex lg:hidden">
                    <div
                        className="fixed inset-0 bg-black/50"
                        onClick={() => setMobileOpen(false)}
                    />
                    <aside className="relative z-10 w-64 bg-navy">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(false)}
                            className="absolute top-4 right-4 text-white/80 hover:text-white"
                            aria-label="Tutup menu"
                        >
                            <X className="h-5 w-5" />
                        </button>
                        {navContent}
                    </aside>
                </div>
            )}

            <div className="flex min-w-0 flex-1 flex-col">
                <header className="flex h-14 items-center justify-between border-b border-border-subtle bg-surface px-4 lg:px-8">
                    <div className="flex items-center gap-3">
                        <button
                            type="button"
                            onClick={() => setMobileOpen(true)}
                            className="p-1.5 text-navy lg:hidden"
                            aria-label="Buka menu"
                        >
                            <Menu className="h-5 w-5" />
                        </button>
                        <span className="text-[11px] font-medium tracking-[0.18em] text-text-muted uppercase">
                            {props.appName}
                        </span>
                    </div>

                    <div className="flex items-center gap-3 text-xs text-text-muted">
                        <span>Perlu Dikirim:</span>
                        <Link
                            href="/orders?status=ready_to_ship"
                            className="bg-navy px-2.5 py-1 text-[11px] font-medium text-white transition-colors hover:bg-navy-hover"
                        >
                            {props.navStats?.readyToShip ?? 0} Order
                        </Link>
                    </div>
                </header>

                {(props.flash.success || props.flash.error) && (
                    <div className="px-4 pt-4 lg:px-8">
                        {props.flash.success && (
                            <div className="border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs font-medium text-emerald-800">
                                {props.flash.success}
                            </div>
                        )}
                        {props.flash.error && (
                            <div className="border border-red-200 bg-red-50 px-4 py-3 text-xs font-medium text-red-700">
                                {props.flash.error}
                            </div>
                        )}
                    </div>
                )}

                <main className="flex-1 p-4 lg:p-8">{children}</main>
            </div>
        </div>
    );
}
