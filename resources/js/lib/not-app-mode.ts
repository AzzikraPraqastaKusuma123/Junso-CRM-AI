/**
 * Mode aplikasi HP "NOT Junso".
 * Dibuka lewat /not-app atau ikon aplikasi di HP, yang mengarah ke /tasks?app=not.
 * Selama jendela itu terbuka, halaman NOT tampil tanpa menu CRM lain.
 */
const KEY = "junso-not-app";

// Sedang keluar dari mode aplikasi: alamat lama yang masih memuat app=not tidak boleh menyimpannya lagi.
let leaving = false;

export function isNotAppMode(): boolean {
    if (typeof window === "undefined") {
        return false;
    }
    // Mode aplikasi HP NOT Junso hanya aktif di APK Android NOT Junso, bukan di web browser.
    if (!navigator.userAgent.includes("JunsoNotAndroid")) {
        try {
            window.sessionStorage.removeItem(KEY);
        } catch {
            // Abaikan: penyimpanan sesi browser tidak tersedia.
        }
        return false;
    }
    try {
        const params = new URLSearchParams(window.location.search);
        if (params.get("app") === "not") {
            if (!leaving) {
                window.sessionStorage.setItem(KEY, "1");
            }
            return true;
        }
        leaving = false;
        return window.sessionStorage.getItem(KEY) === "1";
    } catch {
        return false;
    }
}

export function leaveNotAppMode(): void {
    leaving = true;
    try {
        window.sessionStorage.removeItem(KEY);
    } catch {
        // Abaikan: penyimpanan sesi browser tidak tersedia.
    }
}
