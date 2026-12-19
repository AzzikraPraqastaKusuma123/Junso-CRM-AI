/**
 * Mode aplikasi HP "NOT Junso".
 * Dibuka lewat /not-app atau ikon aplikasi di HP, yang mengarah ke /tasks?app=not.
 * Selama jendela itu terbuka, halaman NOT tampil tanpa menu CRM lain.
 */
const KEY = "junso-not-app";

export function isNotAppMode(): boolean {
    if (typeof window === "undefined") {
        return false;
    }
    try {
        const params = new URLSearchParams(window.location.search);
        if (params.get("app") === "not") {
            window.sessionStorage.setItem(KEY, "1");
            return true;
        }
        return window.sessionStorage.getItem(KEY) === "1";
    } catch {
        return false;
    }
}

export function leaveNotAppMode(): void {
    try {
        window.sessionStorage.removeItem(KEY);
    } catch {
        // Abaikan: penyimpanan sesi browser tidak tersedia.
    }
}
