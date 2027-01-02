import { Link, router, usePage } from "@inertiajs/react";
import {
    ArrowLeft,
    Bell,
    BellOff,
    Download,
    LogOut,
    MoreVertical,
    UserRound,
    WifiOff,
    X,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type { ReactNode } from "react";
import { ErrorBoundary } from "@/components/error-boundary";
import { stopAndroidLive } from "@/lib/attendance-live";
import { csrfHeaders } from "@/lib/instant-chat";
import { leaveNotAppMode } from "@/lib/not-app-mode";
import { safeLocalGet, safeLocalSet } from "@/lib/safe-storage";
import type { SharedProps } from "@/types";

type PushState =
    | "checking"
    | "unsupported"
    | "ios-install"
    | "off"
    | "on"
    | "denied"
    | "busy";

type InstallPromptEvent = Event & {
    prompt: () => Promise<void>;
    userChoice: Promise<{ outcome: "accepted" | "dismissed" }>;
};

const BANNER_HIDDEN_KEY = "junso-not-app-push-banner-hidden";

async function sendJson(
    url: string,
    method: "POST" | "DELETE",
    body: unknown,
): Promise<boolean> {
    const res = await fetch(url, {
        method,
        credentials: "same-origin",
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-Requested-With": "XMLHttpRequest",
            ...csrfHeaders(),
        },
        body: JSON.stringify(body),
    });
    return res.ok;
}

function base64UrlToBytes(value: string): Uint8Array<ArrayBuffer> {
    const padded = (value + "===".slice((value.length + 3) % 4))
        .replace(/-/g, "+")
        .replace(/_/g, "/");
    const raw = window.atob(padded);
    const out = new Uint8Array(new ArrayBuffer(raw.length));
    for (let i = 0; i < raw.length; i++) {
        out[i] = raw.charCodeAt(i);
    }
    return out;
}

function sameServerKey(sub: PushSubscription, key: string): boolean {
    const current = sub.options.applicationServerKey;
    if (!current) {
        return false;
    }
    const a = new Uint8Array(current);
    const b = base64UrlToBytes(key);
    return a.length === b.length && a.every((v, i) => v === b[i]);
}

function isIos(): boolean {
    return (
        /iphone|ipad|ipod/i.test(navigator.userAgent) ||
        (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1)
    );
}

function isStandalone(): boolean {
    return (
        window.matchMedia("(display-mode: standalone)").matches ||
        (navigator as Navigator & { standalone?: boolean }).standalone === true
    );
}

/**
 * Bingkai aplikasi HP "NOT Junso": halaman NOT asli tanpa menu CRM lain.
 * Semua fitur dan hak akses tetap dari halaman NOT, ditambah pasang aplikasi dan notifikasi HP.
 */
export default function NotAppLayout({ children }: { children: ReactNode }) {
    const { props, component } = usePage<SharedProps>();
    const user = props.auth.user;
    const onProfile = component === "account/security";
    const isAndroidApk =
        typeof navigator !== "undefined" &&
        navigator.userAgent.includes("JunsoNotAndroid");

    const [pushState, setPushState] = useState<PushState>("checking");
    const [publicKey, setPublicKey] = useState<string | null>(null);
    const [pushNote, setPushNote] = useState<{
        tone: "success" | "error";
        text: string;
    } | null>(null);
    const [bannerHidden, setBannerHidden] = useState(true);
    const [installEvent, setInstallEvent] = useState<InstallPromptEvent | null>(
        null,
    );
    const [menuOpen, setMenuOpen] = useState(false);
    const [isOnline, setIsOnline] = useState(true);
    const [dismissedFlash, setDismissedFlash] = useState<string | null>(null);
    const [mobileRoomOpen, setMobileRoomOpen] = useState(false);
    const menuRef = useRef<HTMLDivElement | null>(null);
    const [viewport, setViewport] = useState<{
        height: number;
        keyboard: boolean;
    } | null>(null);
    const [androidImeOpen, setAndroidImeOpen] = useState(false);
    const maxViewportHeightRef = useRef<number>(
        typeof window !== "undefined" ? window.innerHeight : 0,
    );

    // Tinggi aplikasi mengikuti area yang terlihat, supaya kolom ketik selalu di atas keyboard.
    useEffect(() => {
        const onAndroidIme = (ev: Event) => {
            const detail = (ev as CustomEvent<{ open?: boolean }>).detail;
            setAndroidImeOpen(Boolean(detail?.open));
        };
        window.addEventListener("junso:android-ime", onAndroidIme);

        const vv = window.visualViewport;
        if (!vv) {
            return () =>
                window.removeEventListener("junso:android-ime", onAndroidIme);
        }
        const update = () => {
            const height = Math.round(vv.height * vv.scale);
            if (window.innerHeight > maxViewportHeightRef.current) {
                maxViewportHeightRef.current = window.innerHeight;
            }
            if (height > maxViewportHeightRef.current) {
                maxViewportHeightRef.current = height;
            }
            const baseline = Math.max(
                window.innerHeight,
                maxViewportHeightRef.current,
            );
            const keyboard = baseline - height > 150;
            setViewport(keyboard ? { height, keyboard } : null);
            if (keyboard && vv.scale <= 1.01) {
                window.scrollTo(0, 0);
            }
        };
        update();
        vv.addEventListener("resize", update);
        return () => {
            window.removeEventListener("junso:android-ime", onAndroidIme);
            vv.removeEventListener("resize", update);
        };
    }, []);

    const flashText = props.flash.error ?? props.flash.success;
    const flashKind = props.flash.error ? "error" : "success";
    const flashKey = flashText ? `${flashKind}:${flashText}` : null;

    useEffect(() => {
        if (!flashText) {
            setDismissedFlash(null);
            return;
        }
        const t = window.setTimeout(() => setDismissedFlash(flashKey), 6000);
        return () => window.clearTimeout(t);
    }, [flashText, flashKey]);

    useEffect(() => {
        if (
            (window as unknown as { JunsoAndroid?: unknown }).JunsoAndroid ||
            navigator.userAgent.includes("JunsoNotAndroid")
        ) {
            document.body.dataset.androidApp = "1";
        }
        setBannerHidden(safeLocalGet(BANNER_HIDDEN_KEY) === "1");
        setIsOnline(window.navigator.onLine);
        const onOnline = () => setIsOnline(true);
        const onOffline = () => setIsOnline(false);
        const onPrompt = (e: Event) => {
            e.preventDefault();
            setInstallEvent(e as InstallPromptEvent);
        };
        const onInstalled = () => setInstallEvent(null);
        const onMobileRoom = (e: Event) => {
            const open = Boolean(
                (e as CustomEvent<{ open?: boolean }>).detail?.open,
            );
            setMobileRoomOpen(open);
        };
        const onDocClick = (e: MouseEvent) => {
            if (
                menuRef.current &&
                !menuRef.current.contains(e.target as Node)
            ) {
                setMenuOpen(false);
            }
        };
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === "Escape") {
                setMenuOpen(false);
            }
        };
        window.addEventListener("online", onOnline);
        window.addEventListener("offline", onOffline);
        window.addEventListener("beforeinstallprompt", onPrompt);
        window.addEventListener("appinstalled", onInstalled);
        window.addEventListener("junso:not-mobile-chat", onMobileRoom);
        document.addEventListener("click", onDocClick);
        document.addEventListener("keydown", onKeyDown);
        return () => {
            window.removeEventListener("online", onOnline);
            window.removeEventListener("offline", onOffline);
            window.removeEventListener("beforeinstallprompt", onPrompt);
            window.removeEventListener("appinstalled", onInstalled);
            window.removeEventListener("junso:not-mobile-chat", onMobileRoom);
            document.removeEventListener("click", onDocClick);
            document.removeEventListener("keydown", onKeyDown);
        };
    }, []);

    // Status notifikasi HP ini. Jika sudah diizinkan, daftarkan ulang diam-diam agar server selalu punya data terbaru.
    useEffect(() => {
        const check = async () => {
            const hasApi =
                "serviceWorker" in navigator &&
                "PushManager" in window &&
                "Notification" in window;
            if (!hasApi) {
                setPushState(
                    isIos() && !isStandalone() ? "ios-install" : "unsupported",
                );
                return;
            }
            let key: string | null = null;
            try {
                const res = await fetch("/not-app/push", {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                });
                const data = res.ok
                    ? ((await res.json()) as {
                          supported: boolean;
                          public_key: string | null;
                      })
                    : null;
                key = data?.supported ? data.public_key : null;
            } catch {
                key = null;
            }
            if (!key) {
                setPushState("unsupported");
                return;
            }
            setPublicKey(key);
            if (Notification.permission === "denied") {
                setPushState("denied");
                return;
            }
            try {
                const reg = await navigator.serviceWorker.ready;
                const sub = await reg.pushManager.getSubscription();
                if (
                    Notification.permission === "granted" &&
                    sub &&
                    sameServerKey(sub, key)
                ) {
                    await sendJson("/not-app/push", "POST", {
                        ...sub.toJSON(),
                        silent: true,
                    });
                    setPushState("on");
                    return;
                }
            } catch {
                // Abaikan: tampilkan tombol aktifkan.
            }
            setPushState("off");
        };
        void check();
    }, []);

    const enablePush = async () => {
        if (!publicKey) {
            return;
        }
        setPushState("busy");
        setPushNote(null);
        try {
            const permission = await Notification.requestPermission();
            if (permission !== "granted") {
                setPushState(permission === "denied" ? "denied" : "off");
                return;
            }
            const reg = await navigator.serviceWorker.ready;
            let sub = await reg.pushManager.getSubscription();
            if (sub && !sameServerKey(sub, publicKey)) {
                await sub.unsubscribe();
                sub = null;
            }
            if (!sub) {
                sub = await reg.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: base64UrlToBytes(publicKey),
                });
            }
            if (!(await sendJson("/not-app/push", "POST", sub.toJSON()))) {
                throw new Error("server");
            }
            setPushState("on");
            setPushNote({
                tone: "success",
                text: "Notifikasi aktif. Notifikasi uji dikirim ke HP ini sekarang.",
            });
        } catch {
            setPushState("off");
            setPushNote({
                tone: "error",
                text: "Notifikasi belum bisa diaktifkan. Pastikan internet tersambung lalu coba lagi.",
            });
        }
    };

    const disablePush = async () => {
        setPushState("busy");
        setPushNote(null);
        try {
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.getSubscription();
            if (sub) {
                await sendJson("/not-app/push", "DELETE", {
                    endpoint: sub.endpoint,
                });
                await sub.unsubscribe();
            }
            setPushNote({
                tone: "success",
                text: "Notifikasi dimatikan untuk HP ini.",
            });
        } catch {
            // Tetap anggap mati di HP ini.
        }
        setPushState("off");
    };

    const installApp = async () => {
        if (!installEvent) {
            return;
        }
        await installEvent.prompt();
        await installEvent.userChoice;
        setInstallEvent(null);
    };

    const hideBanner = () => {
        safeLocalSet(BANNER_HIDDEN_KEY, "1");
        setBannerHidden(true);
    };

    const pushBanner = (() => {
        if (pushState === "ios-install") {
            return (
                <>
                    <b>Notifikasi di iPhone:</b> buka halaman ini di Safari,
                    ketuk Bagikan, pilih Tambah ke Layar Utama, lalu buka NOT
                    Junso dari layar utama.
                </>
            );
        }
        if (pushState === "denied") {
            return (
                <>
                    <b>Notifikasi diblokir.</b> Izinkan notifikasi untuk situs
                    ini lewat pengaturan browser atau pengaturan aplikasi di HP.
                </>
            );
        }
        if (pushState === "off" || pushState === "busy") {
            return (
                <>
                    Aktifkan notifikasi agar NOT baru dan pesan masuk tampil di
                    HP walau aplikasi ditutup.
                </>
            );
        }
        return null;
    })();

    const keyboardOpen = Boolean(viewport?.keyboard) || androidImeOpen;

    return (
        <div
            data-ime-open={keyboardOpen ? "1" : "0"}
            className="not-app flex h-dvh flex-col overflow-hidden bg-surface lg:bg-surface-muted"
            style={viewport ? { height: viewport.height } : undefined}
        >
            <header
                className={`pt-safe relative z-40 shrink-0 bg-navy px-3.5 pb-2.5 text-white shadow-sm ${
                    keyboardOpen
                        ? "hidden"
                        : mobileRoomOpen && !onProfile
                          ? "hidden lg:block"
                          : ""
                }`}
            >
                <div className="mx-auto flex max-w-[1440px] items-center gap-3 pt-2">
                    <Link
                        href="/tasks?app=not"
                        aria-label="Beranda NOT Junso"
                        className="flex min-w-0 flex-1 items-center gap-3"
                    >
                        <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-white/12 ring-1 ring-white/15">
                            <svg
                                viewBox="110 70 292 380"
                                className="h-5 w-5"
                                aria-hidden="true"
                            >
                                <path
                                    d="M320 114 L384 94 V300 A128 128 0 0 1 128 300 H192 A64 64 0 0 0 320 300 Z"
                                    fill="#ffffff"
                                />
                                <circle cx="256" cy="300" r="36" fill="#F2B544" />
                            </svg>
                        </span>
                        <span className="min-w-0 flex-1">
                            <span className="block text-[16px] leading-tight font-bold tracking-tight">
                                NOT Junso
                            </span>
                            <span className="mt-0.5 block truncate text-[11.5px] font-medium text-white/75">
                                {user ? `${user.name} · ${user.role_label}` : ""}
                            </span>
                        </span>
                    </Link>
                    {!isAndroidApk && installEvent && (
                        <button
                            type="button"
                            onClick={() => void installApp()}
                            className="flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1.5 text-xs font-semibold ring-1 ring-white/20 transition hover:bg-white/25"
                        >
                            <Download className="h-3.5 w-3.5" />
                            Pasang
                        </button>
                    )}
                    {!isAndroidApk && pushState === "on" ? (
                        <button
                            type="button"
                            onClick={() => void disablePush()}
                            title="Notifikasi aktif. Ketuk untuk mematikan di HP ini."
                            aria-label="Matikan notifikasi di HP ini"
                            className="flex h-9 w-9 items-center justify-center rounded-full bg-white/15 transition hover:bg-white/25"
                        >
                            <Bell className="h-4 w-4" />
                        </button>
                    ) : !isAndroidApk && pushState === "off" ? (
                        <button
                            type="button"
                            onClick={() => void enablePush()}
                            title="Aktifkan notifikasi di HP ini"
                            aria-label="Aktifkan notifikasi di HP ini"
                            className="flex h-9 w-9 items-center justify-center rounded-full bg-white/10 text-white/75 transition hover:bg-white/20"
                        >
                            <BellOff className="h-4 w-4" />
                        </button>
                    ) : null}
                    <div className="relative" ref={menuRef}>
                        <button
                            type="button"
                            onClick={() => setMenuOpen((v) => !v)}
                            aria-label="Menu aplikasi"
                            className="flex h-9 w-9 items-center justify-center rounded-full bg-white/10 transition hover:bg-white/20"
                        >
                            <MoreVertical className="h-4 w-4" />
                        </button>
                        {menuOpen && (
                            <div className="absolute top-full right-0 mt-1.5 w-56 overflow-hidden rounded-lg border border-border-subtle bg-surface py-1 text-sm text-text-primary shadow-xl">
                                <Link
                                    href="/account/security"
                                    onClick={() => setMenuOpen(false)}
                                    className="flex items-center gap-2.5 px-4 py-2.5 font-medium hover:bg-surface-muted"
                                >
                                    <UserRound className="h-4 w-4 text-text-muted" />
                                    Profil Akun
                                </Link>
                                <div className="my-1 border-t border-border-subtle" />
                                <button
                                    type="button"
                                    onClick={() => {
                                        leaveNotAppMode();
                                        // Pelacak lokasi HP milik akun ini berhenti sebelum keluar.
                                        stopAndroidLive();
                                        router.post("/logout", {
                                            not_app: true,
                                        });
                                    }}
                                    className="flex w-full items-center gap-2.5 px-4 py-2.5 text-left font-medium text-rose-700 hover:bg-rose-50"
                                >
                                    <LogOut className="h-4 w-4" />
                                    Keluar dari akun
                                </button>
                            </div>
                        )}
                    </div>
                </div>
            </header>

            {!isAndroidApk && pushBanner && !bannerHidden && (
                <div className="mx-auto mt-2 flex w-full max-w-[1440px] items-center gap-2 px-2">
                    <div className="flex flex-1 items-center gap-2.5 rounded-xl border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs text-indigo-950">
                        <Bell className="h-4 w-4 shrink-0 text-indigo-700" />
                        <p className="min-w-0 flex-1">{pushBanner}</p>
                        {(pushState === "off" || pushState === "busy") && (
                            <button
                                type="button"
                                onClick={() => void enablePush()}
                                disabled={pushState === "busy"}
                                className="shrink-0 rounded-lg bg-navy px-2.5 py-1.5 text-xs font-semibold text-white hover:bg-navy-hover disabled:opacity-60"
                            >
                                {pushState === "busy"
                                    ? "Memproses..."
                                    : "Aktifkan"}
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={hideBanner}
                            aria-label="Sembunyikan"
                            className="inline-flex shrink-0 items-center justify-center rounded-lg p-1 text-indigo-700 hover:bg-indigo-100"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    </div>
                </div>
            )}

            {pushNote && (
                <div className="mx-auto mt-2 w-full max-w-[1440px] px-2">
                    <div
                        role="status"
                        className={`flex items-center justify-between gap-2 rounded-xl border px-3 py-2 text-xs ${
                            pushNote.tone === "error"
                                ? "border-rose-200 bg-rose-50 text-rose-900"
                                : "border-emerald-200 bg-emerald-50 text-emerald-900"
                        }`}
                    >
                        <span>{pushNote.text}</span>
                        <button
                            type="button"
                            onClick={() => setPushNote(null)}
                            aria-label="Tutup pesan"
                            className="inline-flex shrink-0 items-center justify-center rounded-lg p-1 opacity-70 hover:bg-black/5 hover:opacity-100"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    </div>
                </div>
            )}

            {!isOnline && (
                <div className="mx-auto mt-2 w-full max-w-[1440px] px-2">
                    <p className="flex items-center gap-2 rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        <WifiOff className="h-4 w-4" />
                        Internet HP terputus. Pesan baru muncul lagi setelah
                        tersambung.
                    </p>
                </div>
            )}

            {flashText && flashKey !== dismissedFlash && (
                <div className="top-header-safe fixed inset-x-3 z-50 sm:inset-x-auto sm:right-6 sm:w-full sm:max-w-md">
                    <div
                        role="status"
                        className={`flex items-start justify-between gap-3 rounded-xl border px-4 py-3 text-[13px] font-medium shadow-xl ${
                            flashKind === "error"
                                ? "border-rose-200 bg-rose-50 text-rose-900"
                                : "border-emerald-200 bg-emerald-50 text-emerald-900"
                        }`}
                    >
                        <span className="leading-relaxed">{flashText}</span>
                        <button
                            type="button"
                            onClick={() => setDismissedFlash(flashKey)}
                            aria-label="Tutup pemberitahuan"
                            className="inline-flex shrink-0 items-center justify-center rounded-lg p-1 opacity-70 hover:bg-black/5"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    </div>
                </div>
            )}

            <main
                className={`mx-auto flex min-h-0 w-full max-w-[1440px] flex-1 flex-col ${
                    onProfile
                        ? "overflow-y-auto px-3 pt-3 pb-[max(env(safe-area-inset-bottom),0.75rem)] sm:px-4"
                        : "p-0 lg:px-4 lg:pt-3 lg:pb-3"
                }`}
            >
                {onProfile && (
                    <Link
                        href="/tasks?app=not"
                        className="mb-2 inline-flex h-10 shrink-0 items-center gap-1.5 self-start rounded-lg border border-border-subtle bg-surface px-3 text-[13px] font-medium text-text-primary"
                    >
                        <ArrowLeft className="h-4 w-4" />
                        Kembali ke NOT
                    </Link>
                )}
                <ErrorBoundary resetKey={component} sectionName="Halaman NOT">
                    {children}
                </ErrorBoundary>
            </main>
        </div>
    );
}
