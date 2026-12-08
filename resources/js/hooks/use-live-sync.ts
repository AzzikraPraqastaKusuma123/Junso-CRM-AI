import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';

const DEDICATED_LIVE_PREFIXES = [
    '/tasks',
    '/affiliates',
    '/admin/tokens',
    '/admin/alerts',
    '/account/security',
];

const FAST_SYNC_PREFIXES = ['/karyawan', '/live', '/orders'];

function normalizePath(url: string): string {
    return (url || '/').split('#')[0].split('?')[0] || '/';
}

function isDedicatedLiveRoute(pathname: string): boolean {
    return DEDICATED_LIVE_PREFIXES.some(
        (prefix) => pathname === prefix || pathname.startsWith(`${prefix}/`),
    );
}

function syncIntervalFor(pathname: string): number {
    if (
        FAST_SYNC_PREFIXES.some(
            (prefix) =>
                pathname === prefix || pathname.startsWith(`${prefix}/`),
        )
    ) {
        return 15_000;
    }

    return 20_000;
}

function shouldPauseSync(): boolean {
    if (typeof document === 'undefined') {
        return true;
    }
    if (document.visibilityState !== 'visible') {
        return true;
    }
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
        return true;
    }
    // Jangan ganggu saat modal/drawer sedang terbuka.
    if (document.querySelector('[role="dialog"], [aria-modal="true"]')) {
        return true;
    }
    // Jangan ganggu saat pengguna sedang mengetik atau memilih dropdown.
    const active = document.activeElement as HTMLElement | null;
    if (active) {
        const tag = active.tagName;
        if (
            tag === 'INPUT' ||
            tag === 'TEXTAREA' ||
            tag === 'SELECT' ||
            active.isContentEditable
        ) {
            return true;
        }
    }
    // Jangan ganggu saat ada file yang sudah dipilih untuk diunggah.
    const fileInputs = document.querySelectorAll<HTMLInputElement>(
        'input[type="file"]',
    );
    for (const input of fileInputs) {
        if (input.files && input.files.length > 0) {
            return true;
        }
    }

    return false;
}

/**
 * Sinkronisasi data otomatis tanpa tombol reload di semua halaman CRM
 * (Karyawan, Owner, Administrator). Otomatis jeda saat tab tidak aktif,
 * modal terbuka, atau pengguna sedang mengetik, dan langsung menyegarkan
 * saat tab dibuka kembali.
 */
export function useLiveSync(currentUrl: string) {
    const pathname = normalizePath(currentUrl);
    const dedicated = isDedicatedLiveRoute(pathname);
    const intervalMs = syncIntervalFor(pathname);

    const [isSyncing, setIsSyncing] = useState(false);
    const [lastSyncedAt, setLastSyncedAt] = useState<Date>(() => new Date());
    const inFlightRef = useRef(false);
    const lastRunRef = useRef<number>(Date.now());

    // Catat waktu navigasi terbaru agar halaman baru tidak langsung reload 2x.
    useEffect(() => {
        lastRunRef.current = Date.now();
        setLastSyncedAt(new Date());
    }, [currentUrl]);

    const triggerSync = useCallback(
        (minGapMs = 5_000) => {
            if (dedicated || inFlightRef.current || shouldPauseSync()) {
                return;
            }
            const now = Date.now();
            if (now - lastRunRef.current < minGapMs) {
                return;
            }

            inFlightRef.current = true;
            lastRunRef.current = now;
            setIsSyncing(true);

            router.reload({
                showProgress: false,
                async: true,
                onFinish: () => {
                    inFlightRef.current = false;
                    setIsSyncing(false);
                    setLastSyncedAt(new Date());
                },
                onError: () => {
                    inFlightRef.current = false;
                    setIsSyncing(false);
                },
            });
        },
        [dedicated],
    );

    useEffect(() => {
        if (dedicated) {
            return;
        }

        const timer = window.setInterval(() => {
            triggerSync(Math.max(5_000, intervalMs - 2_000));
        }, intervalMs);

        const onWake = () => {
            if (document.visibilityState === 'visible') {
                triggerSync(5_000);
            }
        };

        document.addEventListener('visibilitychange', onWake);
        window.addEventListener('focus', onWake);
        window.addEventListener('online', onWake);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', onWake);
            window.removeEventListener('focus', onWake);
            window.removeEventListener('online', onWake);
        };
    }, [dedicated, intervalMs, triggerSync]);

    return {
        isSyncing,
        lastSyncedAt,
        dedicated,
    };
}
