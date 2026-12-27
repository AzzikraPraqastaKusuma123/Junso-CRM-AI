import { router } from "@inertiajs/react";

const RELOAD_GUARD_KEY = "junso.auto_reload_at";
const RELOAD_COOLDOWN_MS = 15_000;
const IDLE_RETRY_MS = 1_500;

let pendingUpdate = false;
let pendingReg: ServiceWorkerRegistration | null = null;
let applyingUpdate = false;
let watcherInstalled = false;
let idleTimer: number | null = null;
let navHookInstalled = false;

export function isUserBusyEditing(): boolean {
    if (typeof document === "undefined") {
        return true;
    }
    if (
        document.body.dataset.sidePanel === "open" ||
        document.querySelector('[role="dialog"], [aria-modal="true"]')
    ) {
        return true;
    }
    const active = document.activeElement as HTMLElement | null;
    if (active) {
        const tag = active.tagName;
        if (tag === "SELECT" || active.isContentEditable) {
            return true;
        }
        if (tag === "INPUT" || tag === "TEXTAREA") {
            const field = active as HTMLInputElement | HTMLTextAreaElement;
            const type = (field.getAttribute("type") || "text").toLowerCase();
            const nonTextTypes = new Set([
                "button",
                "submit",
                "reset",
                "checkbox",
                "radio",
            ]);
            if (!nonTextTypes.has(type)) {
                return true;
            }
        }
    }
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

function canReloadNow(force: boolean): boolean {
    if (force || typeof window === "undefined") {
        return true;
    }
    try {
        const last = Number(
            window.sessionStorage.getItem(RELOAD_GUARD_KEY) ?? "0",
        );
        return Date.now() - last >= RELOAD_COOLDOWN_MS;
    } catch {
        return true;
    }
}

function markReloadTimestamp(): void {
    try {
        window.sessionStorage.setItem(RELOAD_GUARD_KEY, String(Date.now()));
    } catch {
        // Abaikan jika sessionStorage dibatasi.
    }
}

async function activateWaitingServiceWorker(): Promise<void> {
    if (typeof navigator === "undefined" || !("serviceWorker" in navigator)) {
        return;
    }
    try {
        const reg =
            pendingReg ?? (await navigator.serviceWorker.getRegistration());
        if (reg && !reg.waiting) {
            await reg.update().catch(() => undefined);
        }
        const waiting = reg?.waiting;
        if (!waiting) {
            return;
        }
        await new Promise<void>((resolve) => {
            let settled = false;
            const done = () => {
                if (!settled) {
                    settled = true;
                    resolve();
                }
            };
            const onChange = () => {
                navigator.serviceWorker.removeEventListener(
                    "controllerchange",
                    onChange,
                );
                done();
            };
            navigator.serviceWorker.addEventListener(
                "controllerchange",
                onChange,
            );
            waiting.postMessage({ type: "SKIP_WAITING" });
            window.setTimeout(() => {
                navigator.serviceWorker.removeEventListener(
                    "controllerchange",
                    onChange,
                );
                done();
            }, 350);
        });
    } catch {
        // Lanjutkan reload agar aset terbaru tetap dimuat dari server.
    }
}

function clearWatchers(): void {
    if (idleTimer !== null) {
        window.clearInterval(idleTimer);
        idleTimer = null;
    }
    if (watcherInstalled && typeof window !== "undefined") {
        document.removeEventListener("focusout", onUserActivitySettle);
        document.removeEventListener("visibilitychange", onUserActivitySettle);
        watcherInstalled = false;
    }
}

async function executeReload(targetHref?: string): Promise<void> {
    if (applyingUpdate || typeof window === "undefined") {
        return;
    }
    applyingUpdate = true;
    pendingUpdate = false;
    clearWatchers();
    markReloadTimestamp();
    await activateWaitingServiceWorker();
    if (targetHref) {
        window.location.assign(targetHref);
    } else {
        window.location.reload();
    }
}

function onUserActivitySettle(): void {
    if (!pendingUpdate || applyingUpdate) {
        return;
    }
    if (!isUserBusyEditing() && canReloadNow(false)) {
        void executeReload();
    }
}

function ensureIdleWatcher(): void {
    if (typeof window === "undefined") {
        return;
    }
    if (!watcherInstalled) {
        watcherInstalled = true;
        document.addEventListener("focusout", onUserActivitySettle);
        document.addEventListener("visibilitychange", onUserActivitySettle);
    }
    if (idleTimer === null) {
        idleTimer = window.setInterval(onUserActivitySettle, IDLE_RETRY_MS);
    }
}

export function hasPendingAutoUpdate(): boolean {
    return pendingUpdate;
}

/**
 * Perbarui aplikasi secara otomatis tanpa menampilkan banner "Muat ulang" manual:
 * - Jika pengguna sedang tidak mengetik / tidak membuka modal / tidak memilih file: langsung aktifkan SW baru dan muat ulang.
 * - Jika pengguna sedang sibuk mengetik/mengisi form: tunggu secara senyap lalu otomatis perbarui begitu selesai mengetik,
 *   menutup modal, atau berpindah halaman (tanpa kehilangan ketikan).
 */
export function scheduleAutoUpdate(options?: {
    force?: boolean;
    waitingReg?: ServiceWorkerRegistration | null;
}): void {
    if (typeof window === "undefined" || applyingUpdate) {
        return;
    }
    if (options?.waitingReg) {
        pendingReg = options.waitingReg;
    }
    pendingUpdate = true;

    const force = Boolean(options?.force);
    if (force) {
        void executeReload();
        return;
    }

    if (!isUserBusyEditing() && canReloadNow(false)) {
        void executeReload();
        return;
    }

    ensureIdleWatcher();
}

/**
 * Pasang pencegat navigasi Inertia dan pemulih error chunk Vite sekali saat bootstrap:
 * - Saat ada pembaruan tertunda dan pengguna mengetuk menu/tautan baru, halaman tujuan langsung dimuat dengan versi terbaru.
 * - Jika chunk JS lama 404 sesaat setelah deploy, aplikasi langsung memulihkan diri dengan memuat versi terbaru.
 */
export function installAutoUpdateHooks(): void {
    if (typeof window === "undefined" || navHookInstalled) {
        return;
    }
    navHookInstalled = true;

    router.on("before", (event) => {
        if (!pendingUpdate || applyingUpdate) {
            return;
        }
        const visit = event.detail.visit;
        if (
            visit.method !== "get" ||
            visit.only.length > 0 ||
            visit.async ||
            visit.prefetch
        ) {
            return;
        }
        if (visit.url.origin !== window.location.origin) {
            return;
        }
        event.preventDefault();
        void executeReload(visit.url.href);
    });

    window.addEventListener("vite:preloadError", (event) => {
        event.preventDefault();
        if (canReloadNow(false)) {
            scheduleAutoUpdate({ force: true });
        }
    });
}
