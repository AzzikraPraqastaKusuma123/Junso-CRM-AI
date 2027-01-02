/**
 * Akses aman ke localStorage dan sessionStorage agar tidak pernah melempar
 * QuotaExceededError atau SecurityError pada mode privat/WebView terbatas.
 */
export function safeLocalGet(key: string): string | null {
    if (typeof window === "undefined") return null;
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

export function safeLocalSet(key: string, value: string): void {
    if (typeof window === "undefined") return;
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Abaikan bila penyimpanan browser penuh atau diblokir.
    }
}

export function safeLocalRemove(key: string): void {
    if (typeof window === "undefined") return;
    try {
        window.localStorage.removeItem(key);
    } catch {
        // Abaikan bila penyimpanan browser diblokir.
    }
}

export function safeSessionGet(key: string): string | null {
    if (typeof window === "undefined") return null;
    try {
        return window.sessionStorage.getItem(key);
    } catch {
        return null;
    }
}

export function safeSessionSet(key: string, value: string): void {
    if (typeof window === "undefined") return;
    try {
        window.sessionStorage.setItem(key, value);
    } catch {
        // Abaikan bila penyimpanan sesi penuh atau diblokir.
    }
}

export function safeSessionRemove(key: string): void {
    if (typeof window === "undefined") return;
    try {
        window.sessionStorage.removeItem(key);
    } catch {
        // Abaikan bila penyimpanan sesi diblokir.
    }
}
