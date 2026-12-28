import { useCallback, useEffect, useRef, useState } from "react";
import { scheduleAutoUpdate } from "@/lib/auto-updater";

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

const PULSE_INTERVAL_MS = 12_000;
const INITIAL_DELAY_MS = 3_000;

/**
 * Detak real-time terpadu tiap 12 detik ke /live/pulse:
 * - Mendeteksi deploy build baru secara otomatis lalu memperbarui tampilan sendiri tanpa banner manual
 *   (jika sedang mengetik/mengisi form, menunggu senyap lalu langsung memperbarui begitu selesai).
 * - Memicu pembaruan cepat untuk Lonceng Aktivitas, Chat NOT, Asisten Junso (LIVE dan konten),
 *   Alert Sistem, dan Briefing Asisten AI tanpa membebani server hosting.
 */
export function useRealtimePulse(enabled: boolean) {
    const [checkingUpdate, setCheckingUpdate] = useState(false);
    const [updateCheckNote, setUpdateCheckNote] = useState<string | null>(null);
    const baselineRef = useRef<LivePulsePayload | null>(null);
    const inFlightRef = useRef(false);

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

            let waitingReg: ServiceWorkerRegistration | null = null;
            if ("serviceWorker" in navigator) {
                try {
                    const reg = await navigator.serviceWorker.getRegistration();
                    await reg?.update();
                    if (reg?.waiting) {
                        waitingReg = reg;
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
                if (buildChanged || waitingReg) {
                    setUpdateCheckNote("Memperbarui ke versi terbaru...");
                    scheduleAutoUpdate({ force: true, waitingReg });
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
    }, [checkingUpdate]);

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
                    scheduleAutoUpdate();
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

        const kickoff = window.setTimeout(() => void tick(), INITIAL_DELAY_MS);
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
            window.clearTimeout(kickoff);
            window.clearInterval(timer);
            document.removeEventListener("visibilitychange", onWake);
            window.removeEventListener("focus", onWake);
            window.removeEventListener("online", onWake);
        };
    }, [enabled]);

    return {
        checkingUpdate,
        updateCheckNote,
        checkForUpdatesNow,
    };
}
