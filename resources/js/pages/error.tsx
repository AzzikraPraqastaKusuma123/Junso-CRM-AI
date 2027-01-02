import { Head } from "@inertiajs/react";
import { AlertTriangle, ArrowLeft, Home, RefreshCw, ShieldAlert } from "lucide-react";

type Props = {
    status: number;
    message?: string | null;
};

const COPY: Record<number, { title: string; detail: string }> = {
    403: {
        title: "Akses tidak diizinkan",
        detail: "Akun Anda tidak memiliki izin untuk membuka halaman atau menjalankan aksi ini. Hubungi Administrator bila Anda membutuhkan akses.",
    },
    404: {
        title: "Halaman tidak ditemukan",
        detail: "Tautan yang Anda buka mungkin sudah dipindahkan, dihapus, atau alamatnya keliru.",
    },
    419: {
        title: "Sesi formulir kedaluwarsa",
        detail: "Halaman terlalu lama tidak aktif sehingga token keamanan perlu disegarkan. Muat ulang halaman lalu kirim ulang.",
    },
    429: {
        title: "Terlalu banyak permintaan",
        detail: "Sistem sedang menahan permintaan beruntun untuk menjaga kestabilan server. Tunggu beberapa detik lalu coba lagi.",
    },
    500: {
        title: "Gangguan sementara di server",
        detail: "Server mengalami kendala saat memproses permintaan ini. Data Anda aman; silakan coba lagi sebentar lagi.",
    },
    503: {
        title: "Sistem sedang pemeliharaan",
        detail: "CRM Junso sedang diperbarui. Tunggu beberapa saat lalu muat ulang halaman.",
    },
};

export default function ErrorPage({ status, message }: Props) {
    const info = COPY[status] ?? {
        title: `Kendala sistem (${status})`,
        detail: "Permintaan belum bisa diselesaikan saat ini. Silakan muat ulang atau kembali ke Beranda.",
    };
    const isForbidden = status === 403;
    const isPublicPath =
        typeof window !== "undefined" &&
        (window.location.pathname.startsWith("/f/") ||
            window.location.pathname.startsWith("/klaim-poin"));
    const canGoBack =
        typeof window !== "undefined" && window.history.length > 1;

    const handleBack = () => {
        if (window.history.length > 1) {
            window.history.back();
        } else {
            window.location.href = isPublicPath ? "https://junso.id" : "/";
        }
    };

    return (
        <div className="flex min-h-dvh items-center justify-center bg-surface-muted p-4">
            <Head title={`${status} — ${info.title}`} />
            <div className="w-full max-w-md rounded-[10px] border border-border-subtle bg-surface p-6 text-center">
                <div
                    className={`mx-auto flex h-12 w-12 items-center justify-center rounded-full ${
                        isForbidden
                            ? "bg-amber-50 text-amber-700"
                            : "bg-rose-50 text-danger"
                    }`}
                >
                    {isForbidden ? (
                        <ShieldAlert className="h-6 w-6" />
                    ) : (
                        <AlertTriangle className="h-6 w-6" />
                    )}
                </div>
                <p className="mt-3 text-[12px] font-semibold text-text-muted tabular-nums">
                    Kode {status}
                </p>
                <h1 className="mt-1 text-[18px] font-semibold text-text-primary">
                    {info.title}
                </h1>
                <p className="mt-2 text-[13px] leading-relaxed text-text-secondary">
                    {message && message.trim() !== "" ? message : info.detail}
                </p>
                <div className="mt-5 flex flex-wrap items-center justify-center gap-2">
                    {canGoBack && (
                        <button
                            type="button"
                            onClick={handleBack}
                            className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-4 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                        >
                            <ArrowLeft className="h-4 w-4" />
                            Kembali
                        </button>
                    )}
                    <button
                        type="button"
                        onClick={() => window.location.reload()}
                        className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-4 text-[13px] font-medium text-text-primary hover:bg-surface-muted"
                    >
                        <RefreshCw className="h-4 w-4" />
                        Muat ulang
                    </button>
                    {!isPublicPath && (
                        <a
                            href="/"
                            className="inline-flex h-10 items-center justify-center gap-1.5 rounded-lg bg-navy px-4 text-[13px] font-medium text-white hover:bg-navy-hover"
                        >
                            <Home className="h-4 w-4" />
                            Beranda
                        </a>
                    )}
                </div>
            </div>
        </div>
    );
}
