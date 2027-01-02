import { CheckCircle2, Loader2, ShieldCheck, XCircle } from "lucide-react";
import { useState, type MouseEvent } from "react";

import { btn } from "@/components/ui";

type Report = {
    ok: boolean;
    checked_at: string;
    items: { label: string; ok: boolean; detail: string }[];
    hint: string | null;
};

function readXsrfToken(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return m ? decodeURIComponent(m[1]) : "";
}

/** Tombol Cek izin: menanyakan langsung ke Meta atau Threads, hanya membaca. */
export function SocialPermissionCheck({
    url,
    label,
}: {
    url: string;
    label: string;
}) {
    const [busy, setBusy] = useState(false);
    const [report, setReport] = useState<Report | null>(null);
    const [error, setError] = useState("");

    const run = async () => {
        setBusy(true);
        setError("");
        try {
            const res = await fetch(url, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": readXsrfToken(),
                },
            });
            if (res.status === 429) {
                setError("Terlalu sering. Tunggu satu menit lalu coba lagi.");
                return;
            }
            if (!res.ok) {
                setError(`Cek izin gagal, kode ${res.status}.`);
                return;
            }
            setReport((await res.json()) as Report);
        } catch {
            setError(
                "Tidak bisa menghubungi server. Periksa koneksi lalu coba lagi.",
            );
        } finally {
            setBusy(false);
        }
    };

    return (
        <div className="space-y-2">
            <button
                type="button"
                className={btn.secondary}
                onClick={() => void run()}
                disabled={busy}
            >
                {busy ? (
                    <Loader2 className="h-3.5 w-3.5 animate-spin" />
                ) : (
                    <ShieldCheck className="h-3.5 w-3.5" />
                )}
                Cek izin {label}
            </button>
            {error && (
                <p className="rounded-lg bg-red-50 px-2 py-1.5 text-[11.5px] text-red-700">
                    {error}
                </p>
            )}
            {report && (
                <div
                    className={`space-y-1.5 rounded-lg border p-2.5 text-[11.5px] ${report.ok ? "border-emerald-200 bg-emerald-50/60" : "border-red-200 bg-red-50/60"}`}
                >
                    <p
                        className={`font-semibold ${report.ok ? "text-emerald-800" : "text-red-800"}`}
                    >
                        {report.ok
                            ? `Semua izin ${label} siap untuk posting.`
                            : `Ada izin ${label} yang belum siap.`}
                    </p>
                    <ul className="space-y-1">
                        {report.items.map((item) => (
                            <li key={item.label} className="flex gap-1.5">
                                {item.ok ? (
                                    <CheckCircle2
                                        className="mt-px h-3.5 w-3.5 shrink-0 text-emerald-700"
                                        aria-label="Siap"
                                    />
                                ) : (
                                    <XCircle
                                        className="mt-px h-3.5 w-3.5 shrink-0 text-red-700"
                                        aria-label="Belum siap"
                                    />
                                )}
                                <span className="min-w-0 break-words">
                                    <span className="font-medium text-text-primary">
                                        {item.label}.
                                    </span>{" "}
                                    <span className="text-text-muted">
                                        {item.detail}
                                    </span>
                                </span>
                            </li>
                        ))}
                    </ul>
                    {report.hint && (
                        <p className="rounded-md bg-surface px-2 py-1.5 text-text-primary">
                            Langkah perbaikan: {report.hint}
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * Di CRM lokal, login Meta atau Threads dengan aplikasi yang sama menimpa pilihan Halaman dan izin
 * di hosting. Tombol sambungkan meminta konfirmasi dulu lalu mengirim tanda confirm_local.
 */
export function guardLocalConnect(
    event: MouseEvent<HTMLAnchorElement>,
    localServer: boolean | undefined,
    platform: string,
): void {
    if (!localServer) {
        return;
    }
    event.preventDefault();
    const ok = window.confirm(
        `Ini CRM lokal, bukan hosting. Bila ${platform} disambungkan di sini memakai aplikasi Meta yang sama dengan hosting, login ini menimpa pilihan Halaman dan izin di crm.junso.id, sehingga posting otomatis di hosting gagal. Lanjutkan hanya bila memakai aplikasi Meta terpisah untuk lokal.`,
    );
    if (ok) {
        const href = event.currentTarget.href;
        window.location.href = `${href}${href.includes("?") ? "&" : "?"}confirm_local=1`;
    }
}
