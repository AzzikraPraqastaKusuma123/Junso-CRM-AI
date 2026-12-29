/**
 * Baca lokasi sekali saat absen. Di aplikasi Android CRM Junso 1.3.4 ke atas, lokasi diambil langsung
 * oleh Android lewat jembatan JunsoAndroid, termasuk tanda lokasi palsu. Di browser dan aplikasi lama,
 * dipakai GPS browser. Lokasi tidak dilacak terus dan tidak memakai posisi lama yang tersimpan.
 */

export type GeoFix = {
    lat: number;
    lng: number;
    accuracy: number;
    mock: boolean | null;
    source: "android" | "browser";
};

export type GeoErrorKind =
    "denied" | "off" | "timeout" | "unsupported" | "old_app";

export class GeoError extends Error {
    constructor(
        public kind: GeoErrorKind,
        message: string,
    ) {
        super(message);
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

export function isAndroidApp(): boolean {
    return bridge() !== null;
}

/** Tunggu satu balasan berawalan tertentu dari aplikasi Android. */
function ask(
    android: Bridge,
    message: string,
    prefix: string,
    timeoutMs: number,
): Promise<string | null> {
    return new Promise((resolve) => {
        const onMessage = (event: MessageEvent) => {
            const data = typeof event.data === "string" ? event.data : "";
            if (!data.startsWith(prefix)) return;
            cleanup();
            resolve(data.slice(prefix.length));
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

const OLD_APP =
    "Aplikasi CRM Junso di HP ini belum bisa membaca lokasi. Perbarui aplikasi ke versi terbaru lewat menu Unduh Aplikasi, lalu buka lagi halaman Absensi.";

async function fromAndroid(android: Bridge): Promise<GeoFix | "old"> {
    const pong = await ask(android, "geo-ping", "geo-pong", 1500);
    if (pong === null) return "old";

    const reply = await ask(android, "geo", "geo:", 25000);
    if (reply === null) {
        throw new GeoError(
            "timeout",
            "Lokasi belum terbaca. Pastikan GPS menyala, lalu coba lagi di dekat pintu atau jendela.",
        );
    }
    let data: {
        ok?: boolean;
        error?: string;
        lat?: number;
        lng?: number;
        accuracy?: number;
        mock?: boolean;
    };
    try {
        data = JSON.parse(reply);
    } catch {
        throw new GeoError(
            "timeout",
            "Jawaban lokasi dari HP tidak terbaca. Coba lagi.",
        );
    }
    if (
        !data.ok ||
        typeof data.lat !== "number" ||
        typeof data.lng !== "number"
    ) {
        if (data.error === "denied") {
            throw new GeoError(
                "denied",
                "Izin lokasi untuk CRM Junso ditolak. Buka Pengaturan HP, pilih Aplikasi, CRM Junso, Izin, Lokasi, lalu pilih Izinkan saat aplikasi digunakan.",
            );
        }
        if (data.error === "off") {
            throw new GeoError(
                "off",
                "GPS di HP masih mati. Nyalakan Lokasi dari menu atas layar HP, lalu coba lagi.",
            );
        }
        throw new GeoError(
            "timeout",
            "Lokasi belum terbaca. Pastikan GPS menyala, lalu coba lagi di dekat pintu atau jendela.",
        );
    }

    return {
        lat: data.lat,
        lng: data.lng,
        accuracy: Math.round(data.accuracy ?? 9999),
        mock: typeof data.mock === "boolean" ? data.mock : null,
        source: "android",
    };
}

function fromBrowser(inOldApp: boolean): Promise<GeoFix> {
    return new Promise((resolve, reject) => {
        if (!navigator.geolocation) {
            reject(
                new GeoError(
                    inOldApp ? "old_app" : "unsupported",
                    inOldApp
                        ? OLD_APP
                        : "Browser ini tidak bisa membaca lokasi. Pakai Chrome terbaru atau aplikasi CRM Junso.",
                ),
            );
            return;
        }
        navigator.geolocation.getCurrentPosition(
            (pos) =>
                resolve({
                    lat: pos.coords.latitude,
                    lng: pos.coords.longitude,
                    accuracy: Math.round(pos.coords.accuracy),
                    mock: null,
                    source: "browser",
                }),
            (err) => {
                if (err.code === err.PERMISSION_DENIED) {
                    reject(
                        new GeoError(
                            inOldApp ? "old_app" : "denied",
                            inOldApp
                                ? OLD_APP
                                : "Izin lokasi ditolak. Ketuk ikon gembok di samping alamat situs, pilih Izin, lalu izinkan Lokasi.",
                        ),
                    );
                } else if (err.code === err.POSITION_UNAVAILABLE) {
                    reject(
                        new GeoError(
                            "off",
                            "GPS belum menyala atau sinyal lemah. Nyalakan Lokasi di HP, lalu coba lagi.",
                        ),
                    );
                } else {
                    reject(
                        new GeoError(
                            "timeout",
                            "Lokasi belum terbaca. Coba lagi di dekat pintu atau jendela.",
                        ),
                    );
                }
            },
            { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 },
        );
    });
}

let inFlightGeo: Promise<GeoFix> | null = null;

export function readLocation(): Promise<GeoFix> {
    if (inFlightGeo) return inFlightGeo;
    const run = (async () => {
        const android = bridge();
        if (android) {
            const fix = await fromAndroid(android);
            if (fix !== "old") return fix;

            return fromBrowser(true);
        }

        return fromBrowser(false);
    })();
    inFlightGeo = run.finally(() => {
        inFlightGeo = null;
    });
    return inFlightGeo;
}

/** Format jarak meter menjadi teks ringkas untuk peta dan kartu status. */
export function formatDistance(meters: number): string {
    const rounded = Math.max(0, Math.round(meters));
    if (rounded < 1000) return `${rounded.toLocaleString("id-ID")} m`;
    return `${(rounded / 1000).toLocaleString("id-ID", { maximumFractionDigits: 2 })} km`;
}

/** Jarak Haversine dalam meter, hanya untuk pratinjau di layar. Keputusan tetap di server. */
export function distanceMeters(
    lat1: number,
    lng1: number,
    lat2: number,
    lng2: number,
): number {
    const rad = (d: number) => (d * Math.PI) / 180;
    const dLat = rad(lat2 - lat1);
    const dLng = rad(lng2 - lng1);
    const a =
        Math.sin(dLat / 2) ** 2 +
        Math.cos(rad(lat1)) * Math.cos(rad(lat2)) * Math.sin(dLng / 2) ** 2;

    return 6371000 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

/** Status izin lokasi dan GPS di HP, untuk pop up "Aktifkan lokasi GPS". */
export type GpsState = {
    perm: "granted" | "prompt" | "denied" | "unknown";
    on: boolean | null;
    android: boolean;
};

let inFlightState: Promise<GpsState> | null = null;

async function browserGpsState(): Promise<GpsState> {
    let perm: GpsState["perm"] = "unknown";
    try {
        const status = await navigator.permissions?.query({
            name: "geolocation" as PermissionName,
        });
        if (status) perm = status.state as GpsState["perm"];
    } catch {
        perm = "unknown";
    }
    if (perm !== "granted" || !navigator.geolocation) {
        return { perm, on: null, android: false };
    }
    const on = await new Promise<boolean | null>((resolve) => {
        navigator.geolocation.getCurrentPosition(
            () => resolve(true),
            (err) =>
                resolve(err.code === err.POSITION_UNAVAILABLE ? false : null),
            { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 },
        );
    });
    return { perm, on, android: false };
}

/**
 * Baca status tanpa memunculkan permintaan izin. Aplikasi Android 1.3.7 ke atas menjawab langsung;
 * aplikasi lama yang tidak menjawab dianggap tidak diketahui supaya pop up tidak muncul tanpa alasan.
 */
export function gpsState(): Promise<GpsState> {
    if (inFlightState) return inFlightState;
    const run = (async (): Promise<GpsState> => {
        const android = bridge();
        if (!android) return browserGpsState();
        const reply = await ask(android, "geo-status", "geo-status:", 1500);
        if (reply === null) return { perm: "unknown", on: null, android: true };
        try {
            const data = JSON.parse(reply) as { perm?: string; on?: boolean };
            const perm =
                data.perm === "granted" ||
                data.perm === "prompt" ||
                data.perm === "denied"
                    ? data.perm
                    : "unknown";
            return {
                perm,
                on: typeof data.on === "boolean" ? data.on : null,
                android: true,
            };
        } catch {
            return { perm: "unknown", on: null, android: true };
        }
    })();
    inFlightState = run.finally(() => {
        inFlightState = null;
    });
    return inFlightState;
}

/** Aplikasi Android bisa membuka pengaturan Lokasi atau izin aplikasi. Di browser tidak bisa, jadi false. */
export function openGpsSettings(target: "location" | "app"): boolean {
    const android = bridge();
    if (!android) return false;
    android.postMessage(
        target === "location" ? "location-settings" : "app-settings",
    );
    return true;
}
