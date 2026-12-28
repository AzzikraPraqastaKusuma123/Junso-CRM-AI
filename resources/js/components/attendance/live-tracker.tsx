import { useEffect, useRef, useState } from "react";
import {
    ATTENDANCE_REFRESH_EVENT,
    fetchAttendanceSummary,
    startAndroidLive,
    stopAndroidLive,
    watchBrowserLocation,
    type AttendanceSummary,
} from "@/lib/attendance-live";

/**
 * Status absensi untuk menu: tanda merah menyala bila lewat jam peringatan dan belum absen,
 * angka pengajuan untuk Owner, dan apakah titik real time sedang wajib dibagikan.
 * Dibaca saat halaman dibuka, tiap 60 detik selama tab terlihat, dan setelah absen.
 */
export function useAttendanceStatus(
    enabled: boolean,
): AttendanceSummary | null {
    const [status, setStatus] = useState<AttendanceSummary | null>(null);
    useEffect(() => {
        if (!enabled) return;
        let alive = true;
        const load = () => {
            if (document.visibilityState !== "visible") return;
            void fetchAttendanceSummary().then((s) => {
                if (alive && s) setStatus(s);
            });
        };
        load();
        const timer = window.setInterval(load, 60_000);
        const onVisible = () => load();
        window.addEventListener(ATTENDANCE_REFRESH_EVENT, load);
        document.addEventListener("visibilitychange", onVisible);
        return () => {
            alive = false;
            window.clearInterval(timer);
            window.removeEventListener(ATTENDANCE_REFRESH_EVENT, load);
            document.removeEventListener("visibilitychange", onVisible);
        };
    }, [enabled]);
    return status;
}

/** Jumlah dan warna tanda di menu Absensi. */
export function attendanceBadge(status: AttendanceSummary | null): {
    count: number;
    pulse: boolean;
} {
    if (!status) return { count: 0, pulse: false };
    const own = status.alert === "late_missing" ? 1 : 0;
    const owner = status.owner?.count ?? 0;
    return {
        count: own + owner,
        pulse: own > 0 || (status.owner?.missing ?? 0) > 0,
    };
}

/**
 * Menyalakan pembagian titik kerja selama status live dari server benar.
 * Di aplikasi Android baru, layanan Android yang mengirim titik, juga saat layar terkunci.
 * Di browser, titik dikirim selama halaman CRM terbuka.
 */
export function AttendanceLiveTracker({
    status,
}: {
    status: AttendanceSummary | null;
}) {
    const live = status?.live === true;
    const androidOn = useRef(false);
    const [, setTick] = useState(0);

    useEffect(() => {
        if (!live) {
            if (androidOn.current) {
                stopAndroidLive();
                androidOn.current = false;
            }
            return;
        }
        let cancelled = false;
        let stopBrowser: (() => void) | null = null;
        void (async () => {
            const answer = await startAndroidLive();
            if (cancelled) return;
            if (answer === "on") {
                androidOn.current = true;
                return;
            }
            stopBrowser = await watchBrowserLocation(() =>
                setTick((n) => n + 1),
            );
            if (cancelled) stopBrowser();
        })();
        return () => {
            cancelled = true;
            stopBrowser?.();
        };
    }, [live]);

    return null;
}
