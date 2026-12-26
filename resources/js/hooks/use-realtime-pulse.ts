import { useCallback, useEffect, useRef, useState } from "react";

export type LivePulsePayload = {
    build_version: string;
    latest_not_msg_id: number;
    latest_task_id: number;
    latest_activity_id: number;
    latest_alert_id: number;
    latest_wa_msg_id: number;
    latest_briefing_at: string | null;
    active_live_count: number;
    apk_version_code: number;
};

export const PULSE_ACTIVITY_EVENT = "junso:pulse-activity";
export const PULSE_NOT_EVENT = "junso:pulse-not";
export const PULSE_ALERT_EVENT = "junso:pulse-alert";
export const PULSE_BRIEFING_EVENT = "junso:pulse-briefing";

const PULSE_INTERVAL_MS = 5_000;

function isUserBusyEditing(): boolean {
    if (typeof document === "undefined") return true;
    if (
        document.body.dataset.sidePanel === "open" ||
        document.querySelector('[role="dialog"], [aria-modal="true"]')
    ) {
        return true;
    }
    const active = document.activeElement as HTMLElement | null;
    if (active) {
        const tag = active.tagName;
        if (
            tag === "INPUT" ||
            tag === "TEXTAREA" ||
            tag === "SELECT" ||
            active.isContentEditable
        ) {
            return true;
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

/**
 * Detak real-time terpadu tiap 5 detik ke /live/pulse:
 * - Mendeteksi deploy build baru secara otomatis lalu memperbarui tampilan tanpa refresh manual
 *   (atau menampilkan banner aman jika user sedang mengetik/mengisi form).
 * - Memicu pembaruan instan (< 5 detik) untuk Lonceng Aktivitas, Chat NOT, Asisten Junso (LIVE dan konten),
 *   Alert Sistem, dan Briefing Asisten AI.
 */
export function useRealtimePulse(enabled: boolean) {
    const [updatePending, setUpdatePending] = useState(false);
    const [checkingUpdate, setCheckingUpdate] = useState(false);
    const [updateCheckNote, setUpdateCheckNote] = useState<string | null>(null);
    const baselineRef = useRef<LivePulsePayload | null>(null);
    const inFlightRef = useRef(false);
    const reloadedRef = useRef(false);

    const applyBuildUpdate = useCallback(async (forceReload = false) => {
        if (reloadedRef.current) return;
        try {
            if ("serviceWorker" in navigator) {
                const reg = await navigator.serviceWorker.getRegistration();
                await reg?.update();
                reg?.waiting?.postMessage({ type: "SKIP_WAITING" });
            }
        } catch {
            // Abaikan error update SW; reload tetap memuat aset baru.
        }
        if (forceReload || !isUserBusyEditing()) {
            reloadedRef.current = true;
            window.location.reload();
            return;
        }
        setUpdatePending(true);
    }, []);

    const checkForUpdatesNow = useCallback(async () => {
        if (typeof window === "undefined" || checkingUpdate) return;
        setCheckingUpdate(true);
        setUpdateCheckNote(null);
        try {
            const android = (
                window as unknown as {
                    JunsoAndroid?: { postMessage?: (m: string) => void };
                }
            ).JunsoAndroid;
            if (android && typeof android.postMessage === "function") {
                android.postMessage("check-update");
            }

            let swHasWaiting = false;
            if ("serviceWorker" in navigator) {
                try {
                    const reg = await navigator.serviceWorker.getRegistration();
                    await reg?.update();
                    if (reg?.waiting) {
                        swHasWaiting = true;
                    }
                } catch {
                    // Lanjutkan cek ke server.
                }
            }

            const res = await fetch("/live/pulse", {
                headers: { Accept: "application/json" },
                credentials: "same-origin",
                cache: "no-store",
            });
            if (res.ok) {
                const next = (await res.json()) as LivePulsePayload;
                const prev = baselineRef.current;
                const buildChanged = Boolean(
                    prev &&
                        prev.build_version &&
                        next.build_version &&
                        next.build_version !== prev.build_version,
                );
                baselineRef.current = next;
                if (buildChanged || swHasWaiting) {
                    setUpdateCheckNote("Versi baru ditemukan, memuat ulang...");
                    await applyBuildUpdate(true);
                    return;
                }
            }

            setUpdateCheckNote("Sudah memakai versi terbaru.");
            window.setTimeout(() => setUpdateCheckNote(null), 4000);
        } catch {
            setUpdateCheckNote("Gagal memeriksa pembaruan. Coba lagi.");
            window.setTimeout(() => setUpdateCheckNote(null), 4000);
        } finally {
            setCheckingUpdate(false);
        }
    }, [applyBuildUpdate, checkingUpdate]);

    useEffect(() => {
        if (!enabled || typeof window === "undefined") {
            return;
        }

        let cancelled = false;

        const tick = async () => {
            if (
                cancelled ||
                inFlightRef.current ||
                document.visibilityState !== "visible" ||
                navigator.onLine === false
            ) {
                return;
            }
            inFlightRef.current = true;
            try {
                const res = await fetch("/live/pulse", {
                    headers: { Accept: "application/json" },
                    credentials: "same-origin",
                    cache: "no-store",
                });
                if (!res.ok || cancelled) return;
                const next = (await res.json()) as LivePulsePayload;
                const prev = baselineRef.current;
                if (prev === null) {
                    baselineRef.current = next;
                    return;
                }

                if (
                    next.build_version &&
                    prev.build_version &&
                    next.build_version !== prev.build_version
                ) {
                    baselineRef.current = next;
                    void applyBuildUpdate(false);
                    return;
                }

                if (next.latest_activity_id > prev.latest_activity_id) {
                    window.dispatchEvent(
                        new CustomEvent(PULSE_ACTIVITY_EVENT, { detail: next }),
                    );
                }

                if (
                    next.latest_not_msg_id > prev.latest_not_msg_id ||
                    next.latest_task_id > prev.latest_task_id
                ) {
                    window.dispatchEvent(
                        new CustomEvent(PULSE_NOT_EVENT, { detail: next }),
                    );
                }

                if (next.latest_alert_id !== prev.latest_alert_id) {
                    window.dispatchEvent(
                        new CustomEvent(PULSE_ALERT_EVENT, { detail: next }),
                    );
                }

                if (
                    next.latest_briefing_at !== prev.latest_briefing_at ||
                    next.active_live_count !== prev.active_live_count
                ) {
                    window.dispatchEvent(
                        new CustomEvent(PULSE_BRIEFING_EVENT, { detail: next }),
                    );
                }

                baselineRef.current = next;
            } catch {
                // Jaringan putus sementara; cek lagi pada siklus 5 detik berikutnya.
            } finally {
                inFlightRef.current = false;
            }
        };

        void tick();
        const timer = window.setInterval(() => void tick(), PULSE_INTERVAL_MS);
        const onWake = () => {
            if (document.visibilityState === "visible") {
                void tick();
            }
        };
        document.addEventListener("visibilitychange", onWake);
        window.addEventListener("focus", onWake);
        window.addEventListener("online", onWake);

        return () => {
            cancelled = true;
            window.clearInterval(timer);
            document.removeEventListener("visibilitychange", onWake);
            window.removeEventListener("focus", onWake);
            window.removeEventListener("online", onWake);
        };
    }, [applyBuildUpdate, enabled]);

    return {
        updatePending,
        checkingUpdate,
        updateCheckNote,
        checkForUpdatesNow,
    };
}
