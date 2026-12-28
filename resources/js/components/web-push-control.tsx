import { BellOff, BellRing } from "lucide-react";
import { useEffect, useState } from "react";

type PushState = "loading" | "off" | "on" | "busy" | "denied" | "unsupported";

function base64UrlToBytes(input: string): Uint8Array<ArrayBuffer> {
    const pad = "=".repeat((4 - (input.length % 4)) % 4);
    const raw = atob((input + pad).replace(/-/g, "+").replace(/_/g, "/"));
    const buf = new ArrayBuffer(raw.length);
    const bytes = new Uint8Array(buf);
    for (let i = 0; i < raw.length; i += 1) {
        bytes[i] = raw.charCodeAt(i);
    }
    return bytes;
}

function sameServerKey(sub: PushSubscription, expectedB64: string): boolean {
    const raw = sub.options?.applicationServerKey;
    if (!raw) return true;
    const expected = base64UrlToBytes(expectedB64);
    const actual = new Uint8Array(raw);
    if (actual.length !== expected.length) return false;
    for (let i = 0; i < actual.length; i += 1) {
        if (actual[i] !== expected[i]) return false;
    }
    return true;
}

async function sendPushJson(
    url: string,
    method: "POST" | "DELETE",
    body: unknown,
): Promise<boolean> {
    const xsrf = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    const res = await fetch(url, {
        method,
        credentials: "same-origin",
        headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": xsrf ? decodeURIComponent(xsrf[1]) : "",
        },
        body: JSON.stringify(body),
    });
    return res.ok;
}

/**
 * Aktivasi Web Push untuk browser HP (Chrome/Edge/Safari PWA) dan komputer.
 * Tidak tampil di dalam APK Android karena APK sudah memakai notifikasi native Android.
 */
export function WebPushNotificationControl({ role }: { role: string }) {
    const [state, setState] = useState<PushState>("loading");
    const [publicKey, setPublicKey] = useState<string | null>(null);
    const [note, setNote] = useState<string | null>(null);

    const eligible =
        role === "owner" || role === "karyawan" || role === "administrator";

    useEffect(() => {
        if (!eligible || typeof window === "undefined") {
            setState("unsupported");
            return;
        }
        // Di dalam APK Android, notifikasi native sudah aktif lewat NotificationHelper.
        if (
            (window as unknown as { JunsoAndroid?: unknown }).JunsoAndroid ||
            navigator.userAgent.includes("JunsoNotAndroid")
        ) {
            setState("unsupported");
            return;
        }
        const hasApi =
            "serviceWorker" in navigator &&
            "PushManager" in window &&
            "Notification" in window;
        if (!hasApi) {
            setState("unsupported");
            return;
        }

        let cancelled = false;
        const init = async () => {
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
                const key = data?.supported ? data.public_key : null;
                if (cancelled) return;
                if (!key) {
                    setState("unsupported");
                    return;
                }
                setPublicKey(key);
                if (Notification.permission === "denied") {
                    setState("denied");
                    return;
                }
                const reg = await navigator.serviceWorker.ready;
                const sub = await reg.pushManager.getSubscription();
                if (cancelled) return;
                if (
                    Notification.permission === "granted" &&
                    sub &&
                    sameServerKey(sub, key)
                ) {
                    await sendPushJson("/not-app/push", "POST", {
                        ...sub.toJSON(),
                        silent: true,
                    });
                    if (!cancelled) setState("on");
                    return;
                }
                setState("off");
            } catch {
                if (!cancelled) setState("off");
            }
        };
        void init();
        return () => {
            cancelled = true;
        };
    }, [eligible]);

    if (state === "loading" || state === "unsupported") {
        return null;
    }

    const enable = async () => {
        if (!publicKey) return;
        setState("busy");
        setNote(null);
        try {
            const permission = await Notification.requestPermission();
            if (permission !== "granted") {
                setState(permission === "denied" ? "denied" : "off");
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
            if (!(await sendPushJson("/not-app/push", "POST", sub.toJSON()))) {
                throw new Error("failed");
            }
            setState("on");
            setNote("Notifikasi layar HP aktif. Notifikasi uji sudah dikirim.");
        } catch {
            setState("off");
            setNote("Belum bisa mengaktifkan notifikasi. Coba lagi.");
        }
    };

    const disable = async () => {
        setState("busy");
        setNote(null);
        try {
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.getSubscription();
            if (sub) {
                await sendPushJson("/not-app/push", "DELETE", {
                    endpoint: sub.endpoint,
                });
                await sub.unsubscribe();
            }
            setNote("Notifikasi layar dimatikan di perangkat ini.");
        } catch {
            // Tetap anggap mati.
        }
        setState("off");
    };

    return (
        <div className="rounded-lg border border-border-subtle bg-surface-muted/60 p-2.5">
            <div className="flex items-center justify-between gap-2">
                <div className="flex min-w-0 items-center gap-2">
                    {state === "on" ? (
                        <BellRing className="h-4 w-4 shrink-0 text-success" />
                    ) : (
                        <BellOff className="h-4 w-4 shrink-0 text-text-muted" />
                    )}
                    <div className="min-w-0">
                        <p className="text-[12px] font-semibold text-text-primary">
                            Notifikasi Layar HP / Browser
                        </p>
                        <p className="text-[11px] text-text-muted">
                            {state === "on"
                                ? "Aktif — semua kabar CRM tampil di layar meski ditutup."
                                : state === "denied"
                                  ? "Diblokir browser. Izinkan notifikasi di setelan situs."
                                  : "Tampilkan notifikasi semua modul CRM di layar perangkat ini."}
                        </p>
                    </div>
                </div>
                {state !== "denied" && (
                    <button
                        type="button"
                        disabled={state === "busy"}
                        onClick={() =>
                            void (state === "on" ? disable() : enable())
                        }
                        className={`shrink-0 rounded-lg px-2.5 py-1 text-[11px] font-semibold transition-colors disabled:opacity-50 ${
                            state === "on"
                                ? "border border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted"
                                : "bg-navy text-white hover:bg-navy-hover"
                        }`}
                    >
                        {state === "busy"
                            ? "..."
                            : state === "on"
                              ? "Matikan"
                              : "Aktifkan"}
                    </button>
                )}
            </div>
            {note && (
                <p className="mt-1.5 text-[11px] font-medium text-navy">
                    {note}
                </p>
            )}
        </div>
    );
}
