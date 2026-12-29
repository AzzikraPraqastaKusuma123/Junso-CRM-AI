/**
 * Bantuan anti titip absen di sisi HP:
 * - Kode HP acak yang tersimpan di HP ini, dikirim saat absen masuk supaya server tahu absen datang dari HP terdaftar.
 * - Tantangan gerakan acak dari server, diambil setiap kali kamera absen masuk dibuka.
 */

const DEVICE_KEY = "junso-absen-hp";

function randomId(): string {
    const c: Crypto | undefined =
        typeof crypto !== "undefined" ? crypto : undefined;
    if (c && typeof c.randomUUID === "function") {
        return c.randomUUID();
    }
    const bytes = new Uint8Array(16);
    if (c) {
        c.getRandomValues(bytes);
    } else {
        for (let i = 0; i < bytes.length; i++) {
            bytes[i] = Math.floor(Math.random() * 256);
        }
    }
    return Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
}

/** Kode HP ini. Kosong bila penyimpanan browser diblokir. */
export function attendanceDeviceId(): string {
    try {
        let id = window.localStorage.getItem(DEVICE_KEY);
        if (!id || !/^[A-Za-z0-9-]{16,64}$/.test(id)) {
            id = randomId();
            window.localStorage.setItem(DEVICE_KEY, id);
        }
        return id;
    } catch {
        return "";
    }
}

/** Tantangan gerakan untuk foto absen masuk, atau null bila aturan dimatikan atau gagal diambil. */
export async function fetchChallenge(): Promise<string | null> {
    try {
        const res = await fetch("/absensi/tantangan", {
            credentials: "same-origin",
            headers: { Accept: "application/json" },
        });
        if (!res.ok) return null;
        const data = (await res.json()) as { text?: string | null };
        return typeof data.text === "string" && data.text !== ""
            ? data.text
            : null;
    } catch {
        return null;
    }
}
