import { Link } from "@inertiajs/react";
import {
    Check,
    CheckCircle2,
    ChevronRight,
    Copy,
    ExternalLink,
    KeyRound,
    PlugZap,
    X,
} from "lucide-react";
import { useState } from "react";

export type PlatformWizardItem = {
    key: string;
    name: string;
    connected: boolean;
    keysReady: boolean;
    summary: string;
    sectionId?: string;
    redirectUri?: string | null;
    webhookUrl?: string | null;
    scopes: string[];
    portalUrl?: string;
    portalLabel?: string;
    connectUrl?: string | null;
    connectLabel?: string;
    missingKeys: string[];
    /** Alasan sambungan ditolak atau sinkron terus gagal walau token tersimpan. */
    problem?: string | null;
};

export function PlatformSetupWizardBar({
    platforms,
    onSelectSection,
}: {
    platforms: PlatformWizardItem[];
    onSelectSection?: (sectionId: string) => void;
}) {
    const [active, setActive] = useState<PlatformWizardItem | null>(null);
    const [copiedKey, setCopiedKey] = useState<string | null>(null);

    const troubled = (p: PlatformWizardItem) =>
        p.connected && Boolean(p.problem);
    const healthyCount = platforms.filter(
        (p) => p.connected && !p.problem,
    ).length;
    const troubledCount = platforms.filter(troubled).length;

    const copyText = (id: string, text: string) => {
        if (typeof navigator === "undefined" || !navigator.clipboard) return;
        void navigator.clipboard.writeText(text).then(() => {
            setCopiedKey(id);
            window.setTimeout(() => setCopiedKey(null), 1800);
        });
    };

    const jumpToSection = (sectionId?: string) => {
        setActive(null);
        if (!sectionId || typeof document === "undefined") return;
        onSelectSection?.(sectionId);
        window.requestAnimationFrame(() => {
            const el = document.getElementById(sectionId);
            if (el) {
                el.scrollIntoView({ behavior: "smooth", block: "start" });
            }
        });
    };

    return (
        <>
            <section
                aria-label="Panduan hubungkan platform"
                className="rounded-[10px] border border-border-subtle bg-surface p-4 sm:p-5"
            >
                <div className="flex flex-wrap items-center justify-between gap-2 pb-3.5">
                    <div>
                        <h2 className="text-[15px] font-semibold text-text-primary">
                            Panduan Hubungkan Platform (3 Langkah)
                        </h2>
                        <p className="mt-0.5 text-[12.5px] text-text-muted">
                            {healthyCount} dari {platforms.length} jalur sehat
                            {troubledCount > 0
                                ? `, ${troubledCount} bermasalah`
                                : ""}{" "}
                            — klik platform mana pun untuk menyalin URL, cek
                            izin scope, dan sambungkan akun.
                        </p>
                    </div>
                    <Link
                        href="/admin/tokens"
                        className="inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[12.5px] font-medium text-navy transition-colors duration-150 hover:bg-surface-muted"
                    >
                        <PlugZap className="h-3.5 w-3.5" />
                        Diagnostik 12 Jalur →
                    </Link>
                </div>

                <div className="grid grid-cols-1 gap-px overflow-hidden rounded-lg border border-border-subtle bg-border-subtle sm:grid-cols-2 lg:grid-cols-3">
                    {platforms.map((item) => (
                        <button
                            key={item.key}
                            type="button"
                            onClick={() => setActive(item)}
                            className="group flex items-start justify-between gap-3 bg-surface p-3.5 text-left transition-colors duration-150 hover:bg-surface-muted/60"
                        >
                            <div className="min-w-0 flex-1">
                                <div className="flex items-center gap-2">
                                    <span
                                        className={`h-2 w-2 shrink-0 rounded-full ${
                                            troubled(item)
                                                ? "bg-red-500"
                                                : item.connected
                                                  ? "bg-success"
                                                  : item.keysReady
                                                    ? "bg-amber-500"
                                                    : "bg-slate-300"
                                        }`}
                                    />
                                    <span className="truncate text-[13.5px] font-semibold text-text-primary group-hover:text-navy">
                                        {item.name}
                                    </span>
                                </div>
                                <p
                                    className={`mt-1 truncate text-[12px] ${troubled(item) ? "text-red-700" : "text-text-muted"}`}
                                >
                                    {troubled(item)
                                        ? item.problem
                                        : item.summary}
                                </p>
                            </div>
                            <span
                                className={`inline-flex shrink-0 items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-medium ${
                                    troubled(item)
                                        ? "border-red-200 bg-red-50 text-red-700"
                                        : item.connected
                                          ? "border-emerald-200 bg-emerald-50 text-success"
                                          : item.keysReady
                                            ? "border-amber-200 bg-[#FFFBEB] text-amber-800"
                                            : "border-border-subtle bg-surface-muted text-text-secondary"
                                }`}
                            >
                                {troubled(item)
                                    ? "Bermasalah"
                                    : item.connected
                                      ? "Aktif"
                                      : item.keysReady
                                        ? "Perlu OAuth"
                                        : "Siapkan"}
                                <ChevronRight className="h-3 w-3" />
                            </span>
                        </button>
                    ))}
                </div>
            </section>

            {active && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label={`Panduan hubungkan ${active.name}`}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-3 sm:p-4"
                    onClick={() => setActive(null)}
                >
                    <div
                        className="max-h-[90dvh] w-full max-w-xl overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-lg sm:p-6"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-start justify-between gap-3 border-b border-border-subtle pb-3.5">
                            <div>
                                <p className="text-[11.5px] font-medium text-text-muted">
                                    Panduan 3 Langkah · Integrasi API
                                </p>
                                <h3 className="mt-0.5 text-[17px] font-semibold text-text-primary">
                                    Hubungkan {active.name}
                                </h3>
                            </div>
                            <button
                                type="button"
                                onClick={() => setActive(null)}
                                aria-label="Tutup"
                                className="rounded-lg p-1.5 text-text-muted transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>

                        <div className="mt-4 space-y-4 text-[13px]">
                            {troubled(active) && (
                                <div className="rounded-lg border border-red-200 bg-red-50 p-3.5 text-[12.5px] text-red-800">
                                    <p className="font-semibold">
                                        Token tersimpan, tetapi sambungan
                                        bermasalah
                                    </p>
                                    <p className="mt-1 break-words">
                                        {active.problem}
                                    </p>
                                </div>
                            )}
                            {/* Langkah 1 */}
                            <div className="rounded-lg border border-border-subtle p-3.5">
                                <p className="font-semibold text-text-primary">
                                    Langkah 1 — Salin URL dan Scope Wajib
                                </p>
                                <div className="mt-2.5 space-y-2">
                                    {active.redirectUri && (
                                        <div>
                                            <span className="text-[11.5px] font-medium text-text-muted">
                                                Redirect / Callback URL
                                            </span>
                                            <div className="mt-1 flex items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/60 px-2.5 py-1.5">
                                                <code className="min-w-0 flex-1 truncate font-mono text-[11.5px] text-navy">
                                                    {active.redirectUri}
                                                </code>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        copyText(
                                                            "redirect",
                                                            active.redirectUri!,
                                                        )
                                                    }
                                                    className="inline-flex h-7 shrink-0 items-center gap-1 rounded border border-border-subtle bg-surface px-2 text-[11.5px] font-medium text-text-primary hover:bg-surface-muted"
                                                >
                                                    {copiedKey ===
                                                    "redirect" ? (
                                                        <>
                                                            <Check className="h-3 w-3 text-success" />
                                                            Tersalin
                                                        </>
                                                    ) : (
                                                        <>
                                                            <Copy className="h-3 w-3" />
                                                            Salin
                                                        </>
                                                    )}
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                    {active.webhookUrl && (
                                        <div>
                                            <span className="text-[11.5px] font-medium text-text-muted">
                                                Webhook URL
                                            </span>
                                            <div className="mt-1 flex items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/60 px-2.5 py-1.5">
                                                <code className="min-w-0 flex-1 truncate font-mono text-[11.5px] text-navy">
                                                    {active.webhookUrl}
                                                </code>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        copyText(
                                                            "webhook",
                                                            active.webhookUrl!,
                                                        )
                                                    }
                                                    className="inline-flex h-7 shrink-0 items-center gap-1 rounded border border-border-subtle bg-surface px-2 text-[11.5px] font-medium text-text-primary hover:bg-surface-muted"
                                                >
                                                    {copiedKey === "webhook" ? (
                                                        <>
                                                            <Check className="h-3 w-3 text-success" />
                                                            Tersalin
                                                        </>
                                                    ) : (
                                                        <>
                                                            <Copy className="h-3 w-3" />
                                                            Salin
                                                        </>
                                                    )}
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                    {active.scopes.length > 0 && (
                                        <div>
                                            <span className="text-[11.5px] font-medium text-text-muted">
                                                Izin / Scope yang
                                                Direkomendasikan
                                            </span>
                                            <div className="mt-1.5 flex flex-wrap gap-1.5">
                                                {active.scopes.map((sc) => (
                                                    <span
                                                        key={sc}
                                                        className="rounded border border-border-subtle bg-surface-muted px-2 py-0.5 font-mono text-[11px] text-text-secondary"
                                                    >
                                                        {sc}
                                                    </span>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                    {active.portalUrl && (
                                        <a
                                            href={active.portalUrl}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="inline-flex items-center gap-1 pt-1 text-[12px] font-medium text-navy hover:underline"
                                        >
                                            {active.portalLabel ||
                                                "Buka Portal Developer"}
                                            <ExternalLink className="h-3 w-3" />
                                        </a>
                                    )}
                                </div>
                            </div>

                            {/* Langkah 2 */}
                            <div className="rounded-lg border border-border-subtle p-3.5">
                                <div className="flex items-center justify-between gap-2">
                                    <p className="font-semibold text-text-primary">
                                        Langkah 2 — Simpan Kunci API di CRM
                                    </p>
                                    {active.keysReady ? (
                                        <span className="inline-flex items-center gap-1 text-[12px] font-medium text-success">
                                            <CheckCircle2 className="h-3.5 w-3.5" />
                                            Kunci lengkap
                                        </span>
                                    ) : (
                                        <span className="text-[12px] font-medium text-amber-800">
                                            Belum lengkap
                                        </span>
                                    )}
                                </div>
                                {!active.keysReady &&
                                    active.missingKeys.length > 0 && (
                                        <p className="mt-1.5 text-[12px] text-text-muted">
                                            Belum diisi:{" "}
                                            <strong className="text-text-primary">
                                                {active.missingKeys.join(", ")}
                                            </strong>
                                        </p>
                                    )}
                                {active.sectionId && (
                                    <button
                                        type="button"
                                        onClick={() =>
                                            jumpToSection(active.sectionId)
                                        }
                                        className="mt-2.5 inline-flex h-8 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3 text-[12px] font-medium text-text-primary hover:bg-surface-muted"
                                    >
                                        <KeyRound className="h-3.5 w-3.5 text-navy" />
                                        Lompat ke Form Kunci {active.name}
                                    </button>
                                )}
                            </div>

                            {/* Langkah 3 */}
                            <div className="rounded-lg border border-border-subtle p-3.5">
                                <p className="font-semibold text-text-primary">
                                    Langkah 3 — Otorisasi Akun dan Uji Koneksi
                                </p>
                                <p className="mt-1 text-[12px] text-text-muted">
                                    Setelah kunci disimpan, hubungkan akun toko
                                    atau uji koneksi langsung lewat Diagnostik
                                    12 Jalur.
                                </p>
                                <div className="mt-3 flex flex-wrap items-center gap-2">
                                    {active.connectUrl && (
                                        <a
                                            href={active.connectUrl}
                                            className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-[12.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover"
                                        >
                                            <PlugZap className="h-3.5 w-3.5" />
                                            {active.connectLabel ||
                                                `Sambungkan ${active.name}`}
                                        </a>
                                    )}
                                    <Link
                                        href="/admin/tokens"
                                        onClick={() => setActive(null)}
                                        className="inline-flex h-9 items-center gap-1.5 rounded-lg border border-border-subtle bg-surface px-3.5 text-[12.5px] font-medium text-text-primary hover:bg-surface-muted"
                                    >
                                        Buka Diagnostik 12 Jalur
                                    </Link>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}
