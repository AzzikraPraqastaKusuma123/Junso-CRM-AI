import { router, usePage } from "@inertiajs/react";
import {
    Check,
    Copy,
    ExternalLink,
    Globe,
    RefreshCw,
    Smartphone,
    Upload,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { SectionCard, btn } from "@/components/ui";
import { formatDateTime } from "@/lib/format";
import { LATEST_RELEASE } from "@/lib/release-notes";

type Release = {
    available: boolean;
    package: string;
    label?: string;
    version_code?: number;
    version_name?: string;
    notes?: string;
    size?: number;
    uploaded_at?: string;
};

const PACKAGES = [
    {
        id: "id.junso.notapp",
        label: "CRM Junso",
        hint: "Aplikasi untuk tim, membuka crm.junso.id",
    },
    {
        id: "id.junso.notapp.debug",
        label: "CRM Junso Lokal",
        hint: "Aplikasi uji, membuka website di komputer",
    },
];

function formatSize(bytes?: number): string {
    if (!bytes) return "-";
    return bytes >= 1024 * 1024
        ? `${(bytes / 1024 / 1024).toFixed(1)} MB`
        : `${Math.round(bytes / 1024)} KB`;
}

/**
 * Update otomatis aplikasi Android: Admin mengunggah APK, nomor versi dibaca dari APK,
 * lalu aplikasi di HP tim menawarkan pembaruan saat dibuka.
 */
export function AndroidAppReleaseCard() {
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const [releases, setReleases] = useState<Release[]>([]);
    const [file, setFile] = useState<File | null>(null);
    const [notes, setNotes] = useState("");
    const [uploading, setUploading] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);

    const load = useCallback(async () => {
        const rows = await Promise.all(
            PACKAGES.map(async (p) => {
                try {
                    const res = await fetch(
                        `/app/android/latest?package=${encodeURIComponent(p.id)}`,
                        {
                            headers: { Accept: "application/json" },
                            credentials: "same-origin",
                        },
                    );
                    return (await res.json()) as Release;
                } catch {
                    return { available: false, package: p.id } as Release;
                }
            }),
        );
        setReleases(rows);
    }, []);

    useEffect(() => {
        void load();
    }, [load]);

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        if (!file || uploading) return;
        setUploading(true);
        router.post(
            "/app/android",
            { apk: file, notes },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    setFile(null);
                    setNotes("");
                    if (inputRef.current) inputRef.current.value = "";
                    void load();
                },
                onFinish: () => setUploading(false),
            },
        );
    };

    return (
        <SectionCard
            title="Pembaruan Web CRM dan Aplikasi Android"
            subtitle="Pantau versi CRM aktif dan unggah APK versi baru agar aplikasi di HP tim otomatis menawarkan pembaruan."
        >
            <div className="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border-subtle bg-surface-muted/50 px-3.5 py-2.5 text-[13px]">
                <div className="flex min-w-0 items-center gap-2.5">
                    <Globe className="h-4 w-4 shrink-0 text-navy" />
                    <div className="min-w-0">
                        <p className="font-semibold text-text-primary">
                            Web CRM Junso{" "}
                            <span className="ml-1.5 rounded-md bg-navy px-1.5 py-0.5 text-[11px] font-medium text-white tabular-nums">
                                v{LATEST_RELEASE?.version ?? "2026.12.26"}
                            </span>
                        </p>
                        <p className="truncate text-[12px] text-text-muted">
                            Dirilis {LATEST_RELEASE?.date ?? "26 Desember 2026"}{" "}
                            · pembaruan otomatis terdeteksi setiap 5 detik saat
                            deploy
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    onClick={() => void load()}
                    className="inline-flex h-8 shrink-0 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-2.5 text-[12px] font-medium text-text-secondary hover:bg-surface-muted"
                >
                    <RefreshCw className="h-3.5 w-3.5" />
                    Segarkan status
                </button>
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                <div className="space-y-2.5">
                    {PACKAGES.map((p) => {
                        const r = releases.find((x) => x.package === p.id);
                        return (
                            <div
                                key={p.id}
                                className="flex items-start gap-3 rounded-xl border border-border-subtle bg-surface-muted/60 px-3.5 py-3"
                            >
                                <Smartphone className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                                <div className="min-w-0 text-[13px]">
                                    <p className="font-semibold text-text-primary">
                                        {p.label}
                                        {r?.available && (
                                            <span className="ml-2 rounded-md bg-navy px-1.5 py-0.5 text-[11px] font-medium text-white">
                                                versi {r.version_name}
                                            </span>
                                        )}
                                    </p>
                                    <p className="mt-0.5 text-[12px] text-text-muted">
                                        {r?.available
                                            ? `Nomor ${r.version_code} · ${formatSize(r.size)} · diunggah ${formatDateTime(r.uploaded_at ?? "")}`
                                            : `Belum ada APK. ${p.hint}.`}
                                    </p>
                                    {r?.available && r.notes && (
                                        <p className="mt-1 whitespace-pre-line text-[12px] text-text-secondary">
                                            {r.notes}
                                        </p>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                    <AppDownloadPageLink />
                </div>

                <form onSubmit={submit} className="min-w-0 space-y-2.5">
                    <label className="block min-w-0 text-[13px] font-medium text-text-primary">
                        File APK
                        <input
                            ref={inputRef}
                            type="file"
                            accept=".apk,application/vnd.android.package-archive"
                            onChange={(e) =>
                                setFile(e.target.files?.[0] ?? null)
                            }
                            className="mt-1 block w-full min-w-0 max-w-full rounded-xl border border-border-subtle bg-surface px-2.5 py-2 text-[13px] file:mr-2.5 file:rounded-lg file:border-0 file:bg-indigo-50 file:px-2.5 file:py-1.5 file:text-[12px] file:font-medium file:text-navy"
                        />
                    </label>
                    <label className="block text-[13px] font-medium text-text-primary">
                        Catatan perubahan untuk tim
                        <textarea
                            value={notes}
                            onChange={(e) => setNotes(e.target.value)}
                            rows={3}
                            maxLength={1000}
                            placeholder="Misalnya: notifikasi stok dan pesanan sekarang masuk ke HP."
                            className="mt-1 block w-full rounded-xl border border-border-subtle bg-surface px-3 py-2 text-[13px]"
                        />
                    </label>
                    {errors?.apk && (
                        <p className="text-[12px] font-medium text-red-700">
                            {errors.apk}
                        </p>
                    )}
                    <button
                        type="submit"
                        disabled={!file || uploading}
                        className={btn.primary}
                    >
                        <Upload className="h-3.5 w-3.5" />
                        {uploading ? "Mengunggah..." : "Unggah Versi Baru"}
                    </button>
                    <p className="text-[12px] text-text-muted">
                        Nomor versi dibaca otomatis dari APK dan harus lebih
                        baru dari versi yang sudah ada.
                    </p>
                </form>
            </div>
        </SectionCard>
    );
}

/** Tautan halaman khusus unduh aplikasi untuk dibagikan ke tim. */
function AppDownloadPageLink() {
    const [copied, setCopied] = useState(false);
    const url =
        typeof window === "undefined"
            ? "/unduh-aplikasi"
            : `${window.location.origin}/unduh-aplikasi`;

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(url);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            setCopied(false);
        }
    };

    return (
        <div className="rounded-xl border border-border-subtle px-3.5 py-3 text-[13px]">
            <p className="font-semibold text-text-primary">
                Halaman unduh untuk tim
            </p>
            <p className="mt-0.5 text-[12px] text-text-muted">
                Bagikan tautan ini. Isinya versi terbaru, tombol unduh, dan
                cara memasang. APK hanya bisa diunduh setelah masuk.
            </p>
            <div className="mt-2 flex flex-wrap items-center gap-2">
                <code className="min-w-0 flex-1 truncate rounded-lg bg-surface-muted px-2.5 py-1.5 text-[12px] text-text-primary">
                    {url}
                </code>
                <button
                    type="button"
                    onClick={copy}
                    className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-[12px] font-medium text-text-secondary hover:bg-surface-muted"
                >
                    {copied ? (
                        <Check className="h-3.5 w-3.5" />
                    ) : (
                        <Copy className="h-3.5 w-3.5" />
                    )}
                    {copied ? "Tersalin" : "Salin"}
                </button>
                <a
                    href="/unduh-aplikasi"
                    className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle px-2.5 text-[12px] font-medium text-text-secondary hover:bg-surface-muted"
                >
                    <ExternalLink className="h-3.5 w-3.5" />
                    Buka
                </a>
            </div>
        </div>
    );
}
