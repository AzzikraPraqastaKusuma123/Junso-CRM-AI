/**
 * Titik real time selama jam kerja, dari absen masuk sampai absen pulang.
 *
 * Di aplikasi Android CRM Junso 1.3.6 ke atas, halaman meminta aplikasi menyalakan layanan lokasi
 * yang tetap mengirim titik saat layar terkunci, dengan notifikasi tetap di HP. Di browser dan aplikasi lama,
 * titik dikirim selama halaman CRM terbuka. Server memutuskan kapan berhenti, yaitu setelah absen pulang.
 */
import { csrfHeaders } from "@/lib/instant-chat";

export type AttendanceAlert = "late" | "late_missing" | null;

export type AttendanceSummary = {
    required: boolean;
    alert?: AttendanceAlert;
    alert_at?: string;
    live?: boolean;
    live_interval?: number;
    owner?: { requests: number; missing: number; count: number } | null;
};

export const ATTENDANCE_REFRESH_EVENT = "attendance:refresh";

/** Minta menu dan pelacak membaca ulang status absensi, misalnya setelah absen masuk atau pulang. */
export function refreshAttendanceStatus(): void {
    if (typeof window !== "undefined") {
        window.dispatchEvent(new Event(ATTENDANCE_REFRESH_EVENT));
    }
}

type Bridge = {
    postMessage: (message: string) => void;
    addEventListener: (
        type: "message",
        listener: (event: MessageEvent) => void,
    ) => void;
    removeEventListener: (
        type: "message",
        listener: (event: MessageEvent) => void,
    ) => void;
};

function bridge(): Bridge | null {
    if (typeof window === "undefined") return null;
    const candidate = (window as unknown as { JunsoAndroid?: Bridge })
        .JunsoAndroid;
    return candidate &&
        typeof candidate.postMessage === "function" &&
        typeof candidate.addEventListener === "function"
        ? candidate
        : null;
}

/** Kirim pesan ke aplikasi Android lalu tunggu balasan berawalan "live:". Null bila aplikasi lama tidak menjawab. */
function askAndroid(message: string, timeoutMs = 4000): Promise<string | null> {
    const android = bridge();
    if (!android) return Promise.resolve(null);
    return new Promise((resolve) => {
        const onMessage = (event: MessageEvent) => {
            const data = typeof event.data === "string" ? event.data : "";
            if (!data.startsWith("live:")) return;
            cleanup();
            resolve(data.slice(5));
        };
        const timer = window.setTimeout(() => {
            cleanup();
            resolve(null);
        }, timeoutMs);
        const cleanup = () => {
            window.clearTimeout(timer);
            android.removeEventListener("message", onMessage);
        };
        android.addEventListener("message", onMessage);
        android.postMessage(message);
    });
}

/** Nyalakan layanan lokasi aplikasi Android. Hasil: on, denied, atau null bila aplikasi belum mendukung. */
export function startAndroidLive(): Promise<string | null> {
    return askAndroid("live-start", 15000);
}

export function stopAndroidLive(): void {
    bridge()?.postMessage("live-stop");
}

export async function fetchAttendanceSummary(): Promise<AttendanceSummary | null> {
    try {
        const res = await fetch("/absensi/ringkas", {
            credentials: "same-origin",
            headers: { Accept: "application/json" },
        });
        if (!res.ok) return null;
        return (await res.json()) as AttendanceSummary;
    } catch {
        return null;
    }
}

export async function sendLivePing(
    fix: { lat: number; lng: number; accuracy: number },
    source: "browser" | "android",
): Promise<{ tracking: boolean } | null> {
    try {
        const res = await fetch("/absensi/lokasi-langsung", {
            method: "POST",
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                ...csrfHeaders(),
            },
            body: JSON.stringify({
                lat: fix.lat,
                lng: fix.lng,
                accuracy: Math.round(fix.accuracy),
                source,
            }),
        });
        if (!res.ok) return null;
        return (await res.json()) as { tracking: boolean };
    } catch {
        return null;
    }
}

function haversine(
    a: { lat: number; lng: number },
    b: { lat: number; lng: number },
): number {
    const r = 6371000;
    const dLat = ((b.lat - a.lat) * Math.PI) / 180;
    const dLng = ((b.lng - a.lng) * Math.PI) / 180;
    const x =
        Math.sin(dLat / 2) ** 2 +
        Math.cos((a.lat * Math.PI) / 180) *
            Math.cos((b.lat * Math.PI) / 180) *
            Math.sin(dLng / 2) ** 2;
    return r * 2 * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x));
}

/**
 * Pantau GPS browser dan kirim titik bila bergeser minimal 20 m atau sudah 60 detik, paling rapat 10 detik.
 * Hanya berjalan bila izin lokasi sudah diberikan, supaya tidak muncul pertanyaan izin di setiap halaman.
 * Mengembalikan fungsi untuk berhenti.
 */
export async function watchBrowserLocation(
    onStop: () => void,
): Promise<() => void> {
    if (typeof navigator === "undefined" || !navigator.geolocation) {
        return () => undefined;
    }
    try {
        const perm = await navigator.permissions?.query({
            name: "geolocation" as PermissionName,
        });
        if (perm && perm.state !== "granted") return () => undefined;
    } catch {
        // Browser lama tanpa Permissions API: tetap coba, karena izin biasanya sudah diberikan saat absen.
    }
    let last: { lat: number; lng: number; at: number } | null = null;
    let busy = false;
    let stopped = false;
    const id = navigator.geolocation.watchPosition(
        (pos) => {
            if (stopped || busy) return;
            const now = Date.now();
            const p = { lat: pos.coords.latitude, lng: pos.coords.longitude };
            const moved = last ? haversine(last, p) : Infinity;
            const since = last ? now - last.at : Infinity;
            if (since < 10_000 || (moved < 20 && since < 60_000)) return;
            busy = true;
            last = { ...p, at: now };
            void sendLivePing(
                { ...p, accuracy: pos.coords.accuracy },
                "browser",
            ).then((res) => {
                busy = false;
                if (res && res.tracking === false && !stopped) {
                    stopped = true;
                    navigator.geolocation.clearWatch(id);
                    onStop();
                }
            });
        },
        () => undefined,
        { enableHighAccuracy: true, maximumAge: 15_000, timeout: 30_000 },
    );
    return () => {
        stopped = true;
        navigator.geolocation.clearWatch(id);
    };
}
