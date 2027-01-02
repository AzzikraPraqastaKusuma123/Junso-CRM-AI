import { Link } from "@inertiajs/react";
import { AlertTriangle, ChevronDown } from "lucide-react";
import { useState } from "react";

type AlertInfo = {
    count: number;
    critical: boolean;
    title: string;
    channelName: string;
    message: string;
    actionUrl: string | null;
};

type ApiInfo = {
    disconnected: number;
    total: number;
    names: string[];
};

/**
 * Tampilan HP: gangguan API dan koneksi API yang belum terhubung diringkas jadi satu baris kecil
 * yang bisa diketuk, agar judul halaman langsung terlihat. Isi lengkapnya sama dengan kotak
 * peringatan di layar lebar, yang tidak berubah.
 */
export function MobileSystemNotice({
    isAdmin,
    alert,
    api,
    onDismissApi,
}: {
    isAdmin: boolean;
    alert: AlertInfo | null;
    api: ApiInfo | null;
    onDismissApi: () => void;
}) {
    const [open, setOpen] = useState(false);

    if (!isAdmin || (!alert && !api)) {
        return null;
    }

    const parts = [
        alert ? `${alert.count} gangguan API` : null,
        api ? `${api.disconnected} koneksi belum terhubung` : null,
    ].filter(Boolean);
    const critical = alert?.critical ?? false;

    return (
        <div className="mb-3 md:hidden">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-expanded={open}
                className={`flex w-full items-center gap-2 rounded-xl border px-3 py-2 text-left text-xs font-semibold transition-colors ${
                    critical
                        ? "border-rose-200 bg-rose-50 text-rose-900"
                        : "border-amber-200 bg-amber-50 text-amber-900"
                }`}
            >
                <AlertTriangle
                    className={`h-4 w-4 shrink-0 ${critical ? "text-rose-600" : "text-amber-600"}`}
                />
                <span className="min-w-0 flex-1 truncate">
                    {parts.join(" · ")}
                </span>
                <span className="shrink-0 text-[11px] font-medium opacity-75">
                    {open ? "Tutup" : "Lihat"}
                </span>
                <ChevronDown
                    className={`h-4 w-4 shrink-0 opacity-70 transition-transform ${open ? "rotate-180" : ""}`}
                />
            </button>

            {open && (
                <div className="mt-1.5 divide-y divide-border-subtle rounded-xl border border-border-subtle bg-surface text-xs shadow-sm">
                    {alert && (
                        <div className="space-y-2 p-3">
                            <p className="font-semibold text-text-primary">
                                {alert.title}
                            </p>
                            <p className="line-clamp-3 leading-relaxed text-text-muted">
                                {alert.channelName}: {alert.message}
                            </p>
                            {isAdmin ? (
                                <div className="flex gap-2">
                                    {alert.actionUrl && (
                                        <Link
                                            href={alert.actionUrl}
                                            className="flex-1 rounded-lg border border-border-subtle px-3 py-2 text-center font-semibold text-text-primary"
                                        >
                                            Perbaiki
                                        </Link>
                                    )}
                                    <Link
                                        href="/admin/alerts"
                                        className="flex-1 rounded-lg bg-navy px-3 py-2 text-center font-semibold text-white"
                                    >
                                        Lihat Semua Alert
                                    </Link>
                                </div>
                            ) : (
                                <p className="rounded-lg bg-surface-muted px-3 py-2 text-[11px] font-medium text-text-muted">
                                    Administrator yang memperbaiki gangguan ini.
                                </p>
                            )}
                        </div>
                    )}
                    {api && (
                        <div className="space-y-2 p-3">
                            <p className="leading-relaxed text-text-primary">
                                <strong>
                                    {api.disconnected} dari {api.total} koneksi
                                    API belum terhubung:
                                </strong>{" "}
                                <span className="text-text-muted">
                                    {api.names.join(", ")}.
                                </span>
                            </p>
                            <div className="flex gap-2">
                                {isAdmin && (
                                    <Link
                                        href="/settings"
                                        className="flex-1 rounded-lg bg-navy px-3 py-2 text-center font-semibold text-white"
                                    >
                                        Sambungkan API
                                    </Link>
                                )}
                                <button
                                    type="button"
                                    onClick={onDismissApi}
                                    className="flex-1 rounded-lg border border-border-subtle px-3 py-2 font-semibold text-text-muted"
                                >
                                    Sembunyikan
                                </button>
                            </div>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
