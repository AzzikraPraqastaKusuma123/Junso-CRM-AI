import { Link, usePage } from '@inertiajs/react';
import {
    BarChart3,
    CreditCard,
    FileText,
    LayoutGrid,
    MessageSquareQuote,
    Package,
    Settings,
    ShoppingBag,
    Store,
    TicketPercent,
    Users,
} from 'lucide-react';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { home } from '@/routes';
import { dashboard } from '@/routes/admin';
import { index as members } from '@/routes/admin/members';
import { index as memberships } from '@/routes/admin/memberships';
import { index as orders } from '@/routes/admin/orders';
import { index as pages } from '@/routes/admin/pages';
import { index as products } from '@/routes/admin/products';
import { index as reports } from '@/routes/admin/reports';
import { edit as settings } from '@/routes/admin/settings';
import { index as testimonials } from '@/routes/admin/testimonials';
import { index as vouchers } from '@/routes/admin/vouchers';
import type { NavItem } from '@/types';
import type { AdminBadges } from '@/types/admin';
import type { StoreSharedProps } from '@/types/shop';

type AdminNavItem = NavItem & { badgeKey?: keyof AdminBadges };

const navItems: AdminNavItem[] = [
    { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
    { title: 'Produk', href: products(), icon: Package },
    {
        title: 'Pesanan',
        href: orders(),
        icon: ShoppingBag,
        badgeKey: 'pendingOrders',
    },
    { title: 'Member', href: members(), icon: Users },
    {
        title: 'Keanggotaan',
        href: memberships(),
        icon: CreditCard,
        badgeKey: 'pendingMemberships',
    },
    { title: 'Voucher', href: vouchers(), icon: TicketPercent },
    { title: 'Laporan', href: reports(), icon: BarChart3 },
    { title: 'Halaman', href: pages(), icon: FileText },
    { title: 'Testimoni', href: testimonials(), icon: MessageSquareQuote },
    { title: 'Pengaturan', href: settings(), icon: Settings },
];

export function AdminSidebar() {
    const { isCurrentUrl } = useCurrentUrl();
    const page = usePage<StoreSharedProps & { admin: AdminBadges | null }>();
    const brand = page.props.store.name;
    const badges = page.props.admin;

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <span className="font-display text-xl font-semibold tracking-[0.08em] text-white uppercase">
                                    {brand} Admin
                                </span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <SidebarGroup className="px-2 py-0">
                    <SidebarGroupLabel>Pengelolaan</SidebarGroupLabel>
                    <SidebarMenu>
                        {navItems.map((item) => {
                            const count = item.badgeKey
                                ? (badges?.[item.badgeKey] ?? 0)
                                : 0;

                            return (
                                <SidebarMenuItem key={item.title}>
                                    <SidebarMenuButton
                                        asChild
                                        isActive={isCurrentUrl(item.href)}
                                        tooltip={{ children: item.title }}
                                    >
                                        <Link href={item.href} prefetch>
                                            {item.icon && <item.icon />}
                                            <span>{item.title}</span>
                                        </Link>
                                    </SidebarMenuButton>

                                    {count > 0 && (
                                        <>
                                            {/* Lencana jumlah (tampilan sidebar terbuka) */}
                                            <SidebarMenuBadge className="bg-red-600 text-white">
                                                {count > 99 ? '99+' : count}
                                            </SidebarMenuBadge>
                                            {/* Bulatan merah (tampilan sidebar menyusut/ikon) */}
                                            <span className="pointer-events-none absolute top-1.5 right-1.5 hidden h-2 w-2 rounded-full bg-red-600 group-data-[collapsible=icon]:block" />
                                        </>
                                    )}
                                </SidebarMenuItem>
                            );
                        })}
                    </SidebarMenu>
                </SidebarGroup>
            </SidebarContent>

            <SidebarFooter>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            asChild
                            tooltip={{ children: 'Lihat Halaman Depan' }}
                        >
                            <Link href={home()} prefetch>
                                <Store />
                                <span>Lihat Halaman Depan</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
