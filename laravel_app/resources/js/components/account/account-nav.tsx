import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { logout } from '@/routes';
import { addresses, membership, orders, points } from '@/routes/account';
import { edit as profile } from '@/routes/profile';
import { edit as security } from '@/routes/security';

const tabs = [
    { title: 'Pesanan', href: orders() },
    { title: 'Alamat', href: addresses() },
    { title: 'Poin', href: points() },
    { title: 'Skin Club', href: membership() },
    { title: 'Profil', href: profile() },
    { title: 'Keamanan', href: security() },
];

/**
 * Navigasi tab area akun pelanggan (di dalam storefront).
 */
export default function AccountNav() {
    const { isCurrentUrl } = useCurrentUrl();
    const [confirmLogout, setConfirmLogout] = useState(false);

    return (
        <nav className="flex flex-wrap items-center gap-x-6 gap-y-2 border-b border-border-subtle">
            {tabs.map((tab) => {
                const active = isCurrentUrl(tab.href.url);

                return (
                    <Link
                        key={tab.title}
                        href={tab.href}
                        className={`-mb-px border-b-2 pb-3 text-[12px] font-medium tracking-[0.14em] uppercase transition-colors ${
                            active
                                ? 'border-navy text-navy'
                                : 'border-transparent text-text-muted hover:text-navy'
                        }`}
                    >
                        {tab.title}
                    </Link>
                );
            })}

            <button
                type="button"
                onClick={() => setConfirmLogout(true)}
                className="-mb-px ml-auto border-b-2 border-transparent pb-3 text-[12px] font-medium tracking-[0.14em] text-text-muted uppercase transition-colors hover:text-red-600"
            >
                Keluar
            </button>

            <ConfirmDialog
                open={confirmLogout}
                onOpenChange={setConfirmLogout}
                title="Keluar dari akun?"
                description="Anda akan keluar dari akun ini dan kembali sebagai tamu."
                confirmLabel="Keluar"
                cancelLabel="Batal"
                destructive
                onConfirm={() => router.post(logout().url)}
            />
        </nav>
    );
}
