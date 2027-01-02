export function readCsrfToken(): string {
    const meta = document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute("content");
    if (meta) return meta;
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : "";
}

export function jsonCsrfHeaders(): Record<string, string> {
    const token = readCsrfToken();
    return {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
        ...(token ? { "X-CSRF-TOKEN": token, "X-XSRF-TOKEN": token } : {}),
    };
}

export interface FetchJsonResult<T = Record<string, unknown>> {
    ok: boolean;
    status: number;
    data: T | null;
    error: string | null;
}

export async function fetchJson<T = Record<string, unknown>>(
    url: string,
    options: RequestInit = {},
): Promise<FetchJsonResult<T>> {
    const method = (options.method ?? "GET").toUpperCase();
    const isWrite = method !== "GET" && method !== "HEAD";
    const extraHeaders: Record<string, string> =
        options.headers instanceof Headers
            ? Object.fromEntries(options.headers.entries())
            : Array.isArray(options.headers)
              ? Object.fromEntries(options.headers)
              : ((options.headers as Record<string, string> | undefined) ?? {});

    const headers: Record<string, string> = {
        Accept: "application/json",
        "X-Requested-With": "XMLHttpRequest",
        ...(isWrite ? jsonCsrfHeaders() : {}),
        ...extraHeaders,
    };

    try {
        const res = await fetch(url, {
            credentials: "same-origin",
            ...options,
            headers,
        });

        let data: T | null = null;
        try {
            data = (await res.json()) as T;
        } catch {
            data = null;
        }

        if (res.status === 419) {
            return {
                ok: false,
                status: 419,
                data,
                error: "Sesi keamanan kedaluwarsa. Muat ulang halaman lalu coba lagi.",
            };
        }
        if (res.status === 401) {
            return {
                ok: false,
                status: 401,
                data,
                error: "Sesi login berakhir. Silakan login kembali.",
            };
        }
        if (res.status === 403) {
            const msg =
                (data as { message?: string } | null)?.message ||
                "Anda tidak memiliki izin untuk aksi ini.";
            return { ok: false, status: 403, data, error: msg };
        }
        if (!res.ok) {
            const payload = data as {
                message?: string;
                errors?: Record<string, string[]>;
            } | null;
            const firstValidation = payload?.errors
                ? Object.values(payload.errors).flat()[0]
                : null;
            const msg =
                firstValidation ||
                payload?.message ||
                `Permintaan gagal (HTTP ${res.status}). Coba lagi.`;
            return { ok: false, status: res.status, data, error: msg };
        }

        return { ok: true, status: res.status, data, error: null };
    } catch {
        return {
            ok: false,
            status: 0,
            data: null,
            error: "Tidak dapat terhubung ke server. Periksa koneksi internet lalu coba lagi.",
        };
    }
}
