import { router, usePage } from '@inertiajs/react';
import { ChevronsUpDown } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/confirm-dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { UserInfo } from '@/components/user-info';
import { UserMenuContent } from '@/components/user-menu-content';
import { useIsMobile } from '@/hooks/use-mobile';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { logout } from '@/routes';

export function NavUser() {
    const { auth } = usePage().props;
    const { state } = useSidebar();
    const isMobile = useIsMobile();
    const cleanup = useMobileNavigation();
    const [confirmLogout, setConfirmLogout] = useState(false);

    // Dialog konfirmasi hidup di parent ini, bukan di dalam dropdown yang
    // ter-unmount saat ditutup.
    const performLogout = () => {
        cleanup();
        router.flushAll();
        router.post(logout().url);
    };

    if (!auth.user) {
        return null;
    }

    return (
        <SidebarMenu>
            <SidebarMenuItem>
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <SidebarMenuButton
                            size="lg"
                            className="group text-sidebar-accent-foreground data-[state=open]:bg-sidebar-accent"
                            data-test="sidebar-menu-button"
                        >
                            <UserInfo user={auth.user} />
                            <ChevronsUpDown className="ml-auto size-4" />
                        </SidebarMenuButton>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        className="w-(--radix-dropdown-menu-trigger-width) min-w-56 rounded-lg"
                        align="end"
                        side={
                            isMobile
                                ? 'bottom'
                                : state === 'collapsed'
                                  ? 'left'
                                  : 'bottom'
                        }
                    >
                        <UserMenuContent
                            user={auth.user}
                            onRequestLogout={() => setConfirmLogout(true)}
                        />
                    </DropdownMenuContent>
                </DropdownMenu>
            </SidebarMenuItem>

            <ConfirmDialog
                open={confirmLogout}
                onOpenChange={setConfirmLogout}
                title="Keluar dari akun?"
                description="Anda akan keluar dari akun ini dan kembali sebagai tamu."
                confirmLabel="Keluar"
                cancelLabel="Batal"
                destructive
                onConfirm={performLogout}
            />
        </SidebarMenu>
    );
}
