import { Link } from "@inertiajs/react";
import {
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    HelpCircle,
    Sparkles,
    X,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import type { PaginatorLink } from "@/types";

function formatPaginationLabel(raw: string): string {
    return raw
        .replace(/&laquo;/g, "«")
        .replace(/&raquo;/g, "»")
        .replace(/<[^>]+>/g, "")
        .trim();
}

export function Pagination({
    links,
    lastPage,
}: {
    links: PaginatorLink[];
    lastPage: number;
}) {
    if (lastPage <= 1) {
        return null;
    }

    return (
        <nav
            aria-label="Navigasi halaman"
            className="flex flex-wrap items-center gap-1 pt-3"
        >
            {links.map((link, index) => (
                <Link
                    key={index}
                    href={link.url ?? "#"}
                    preserveScroll
                    aria-current={link.active ? "page" : undefined}
                    className={`inline-flex h-8 min-w-8 items-center justify-center rounded-lg border px-2.5 text-xs font-medium tabular-nums transition-colors ${
                        link.active
                            ? "border-navy bg-navy text-white shadow-xs"
                            : "border-border-subtle bg-surface text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    } ${!link.url ? "pointer-events-none opacity-40" : ""}`}
                >
                    {formatPaginationLabel(link.label)}
                </Link>
            ))}
        </nav>
    );
}

export function PageHeader({
    context,
    title,
    description,
    actions,
    backHref,
    backLabel,
}: {
    context?: string;
    title: string;
    description?: string;
    actions?: React.ReactNode;
    backHref?: string;
    backLabel?: string;
}) {
    return (
        <div className="junso-page-header flex flex-wrap items-end justify-between gap-x-6 gap-y-3 pb-1">
            <div className="min-w-[min(100%,18rem)] flex-1">
                {backHref && (
                    <Link
                        href={backHref}
                        className="mb-2 inline-flex items-center gap-1 text-xs font-medium text-text-muted transition-colors hover:text-navy"
                    >
                        <ChevronLeft className="h-3.5 w-3.5" />
                        {backLabel || "Kembali"}
                    </Link>
                )}
                {context && (
                    <p className="mb-1 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">
                        {context}
                    </p>
                )}
                <h1 className="text-xl font-semibold tracking-tight text-text-primary sm:text-[22px]">
                    {title}
                </h1>
                {description && (
                    <p className="mt-1 max-w-2xl text-[13px] leading-relaxed text-text-muted">
                        {description}
                    </p>
                )}
            </div>
            {actions && (
                // HP: satu baris geser (tidak bertumpuk); desktop: rata kanan dan otomatis turun ke baris bawah bila ruang sempit.
                <div className="junso-page-actions no-scrollbar scroll-fade -mx-3 flex w-[calc(100%+1.5rem)] items-center gap-2 overflow-x-auto px-3 pb-0.5 *:shrink-0 [&>div]:contents sm:mx-0 sm:w-auto sm:max-w-full sm:flex-wrap sm:overflow-visible sm:px-0 sm:pb-0 sm:[&>div]:flex">
                    {actions}
                </div>
            )}
        </div>
    );
}

export type WorkflowStepItem = {
    step: number;
    title: string;
    hint?: string;
    count?: number;
    countLabel?: string;
    href?: string;
    onClick?: () => void;
    tone?: "indigo" | "teal" | "amber" | "slate";
};

export function WorkflowStepsBar({
    heading,
    steps,
}: {
    heading?: string;
    steps: WorkflowStepItem[];
}) {
    const gridCols =
        steps.length >= 4
            ? "grid-cols-2 lg:grid-cols-4 junso-steps-4"
            : "grid-cols-1 sm:grid-cols-3";

    const toneBadge: Record<string, string> = {
        indigo: "bg-indigo-50 text-navy ring-1 ring-indigo-200/70",
        teal: "bg-emerald-50 text-emerald-700 ring-1 ring-emerald-200/70",
        amber: "bg-amber-50 text-amber-800 ring-1 ring-amber-200/70",
        slate: "bg-surface-muted text-text-primary ring-1 ring-border-subtle",
    };

    return (
        <section className="rounded-2xl border border-border-subtle/90 bg-surface p-2 shadow-xs">
            {heading && (
                <p className="px-2.5 pt-1 pb-2 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">
                    {heading}
                </p>
            )}
            <div className={`grid gap-2 ${gridCols}`}>
                {steps.map((item) => {
                    const interactive = !!(item.onClick || item.href);
                    const hasCount = typeof item.count === "number";
                    const isAlert =
                        item.tone === "amber" &&
                        hasCount &&
                        (item.count ?? 0) > 0;
                    const inner = (
                        <div
                            className={`group flex h-full items-center justify-between gap-2.5 rounded-xl border px-3.5 py-2.5 transition-all duration-150 ${
                                isAlert
                                    ? "border-amber-200/80 bg-amber-50/40 hover:border-amber-300 hover:bg-amber-50/80"
                                    : "border-transparent bg-surface-muted/45 hover:border-navy/15 hover:bg-surface hover:shadow-xs"
                            } ${interactive ? "cursor-pointer" : ""}`}
                        >
                            <div className="flex min-w-0 items-center gap-3">
                                <span
                                    className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-lg text-[11px] font-bold tabular-nums transition-transform duration-150 group-hover:scale-105 ${
                                        toneBadge[item.tone ?? "indigo"] ??
                                        toneBadge.indigo
                                    }`}
                                >
                                    {item.step}
                                </span>
                                <div className="min-w-0">
                                    <p className="line-clamp-2 text-[12.5px] leading-snug font-semibold text-text-primary group-hover:text-navy sm:text-[13px]">
                                        {item.title}
                                    </p>
                                    {hasCount && item.countLabel && (
                                        <p
                                            className={`text-xs tabular-nums ${
                                                isAlert
                                                    ? "font-semibold text-amber-800"
                                                    : "text-text-muted"
                                            }`}
                                        >
                                            <span className="font-semibold text-text-primary">
                                                {item.count}
                                            </span>{" "}
                                            {item.countLabel}
                                        </p>
                                    )}
                                </div>
                            </div>
                            {interactive && (
                                <ChevronRight className="h-4 w-4 shrink-0 text-text-muted/80 transition-transform duration-150 group-hover:translate-x-0.5 group-hover:text-navy" />
                            )}
                        </div>
                    );

                    if (item.onClick) {
                        return (
                            <button
                                key={item.step}
                                type="button"
                                onClick={item.onClick}
                                className="h-full text-left"
                            >
                                {inner}
                            </button>
                        );
                    }

                    if (item.href) {
                        return (
                            <Link
                                key={item.step}
                                href={item.href}
                                className="h-full"
                            >
                                {inner}
                            </Link>
                        );
                    }

                    return (
                        <div key={item.step} className="h-full">
                            {inner}
                        </div>
                    );
                })}
            </div>
        </section>
    );
}

export function SectionCard({
    title,
    subtitle,
    action,
    children,
    className = "",
}: {
    title: string;
    subtitle?: string;
    action?: React.ReactNode;
    children: React.ReactNode;
    className?: string;
}) {
    return (
        <section
            className={`min-w-0 rounded-2xl border border-border-subtle/90 bg-surface p-4 shadow-xs transition-shadow duration-200 hover:shadow-sm sm:p-5 ${className}`}
        >
            <div className="mb-4 flex flex-wrap items-start justify-between gap-2.5">
                <div className="min-w-0">
                    <h2 className="text-[15px] font-semibold tracking-tight text-text-primary">
                        {title}
                    </h2>
                    {subtitle && (
                        <p className="mt-0.5 text-[12.5px] leading-relaxed text-text-muted">
                            {subtitle}
                        </p>
                    )}
                </div>
                {action && <div className="max-w-full shrink-0">{action}</div>}
            </div>
            {children}
        </section>
    );
}

/**
 * Kelas tombol bersama. Satu tinggi (36px), satu radius, satu bobot huruf,
 * supaya tombol di semua halaman terasa dari sistem yang sama.
 */
const btnBase =
    "inline-flex h-9 items-center justify-center gap-1.5 rounded-xl px-3.5 text-[13px] font-medium whitespace-nowrap transition-all duration-150 active:scale-[0.98] disabled:pointer-events-none disabled:opacity-55 [&_svg]:h-4 [&_svg]:w-4 [&_svg]:shrink-0";

export const btn = {
    primary: `${btnBase} bg-navy text-white shadow-xs hover:bg-navy-hover hover:shadow-sm`,
    secondary: `${btnBase} border border-border-subtle bg-surface text-text-primary shadow-xs hover:border-navy/30 hover:bg-surface-muted/60`,
    ghost: `${btnBase} text-text-muted hover:bg-surface-muted hover:text-text-primary`,
    danger: `${btnBase} border border-red-200 bg-surface text-red-700 shadow-xs hover:bg-red-50`,
} as const;

/**
 * Pilihan periode / mode: kotak abu dengan satu pilihan aktif.
 * Di HP bisa digeser horizontal bila tidak muat.
 */
export function Segmented<T extends string>({
    options,
    value,
    onChange,
    label,
    stretch = false,
}: {
    options: ReadonlyArray<{ key: T; label: string }>;
    value: T;
    onChange: (next: T) => void;
    label: string;
    /** Penuh selebar layar di HP, tiap pilihan sama lebar. */
    stretch?: boolean;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className={`no-scrollbar h-9 max-w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted/70 p-0.5 ${
                stretch
                    ? "flex w-full *:flex-1 max-sm:*:px-1 max-sm:*:text-xs sm:inline-flex sm:w-auto sm:*:flex-none"
                    : "inline-flex"
            }`}
        >
            {options.map((opt) => {
                const active = opt.key === value;
                return (
                    <button
                        key={opt.key}
                        type="button"
                        role="radio"
                        aria-checked={active}
                        onClick={() => onChange(opt.key)}
                        className={`shrink-0 rounded-md px-2.5 text-[13px] font-medium whitespace-nowrap transition-colors ${
                            active
                                ? "bg-surface text-text-primary shadow-xs ring-1 ring-border-subtle"
                                : "text-text-muted hover:text-text-primary"
                        }`}
                    >
                        {opt.label}
                    </button>
                );
            })}
        </div>
    );
}

/** Tab bagian halaman: garis bawah, bukan pil, agar beda dari filter. */
export function Tabs<T extends string>({
    tabs,
    value,
    onChange,
    label,
    className = "",
}: {
    tabs: ReadonlyArray<{ key: T; label: string; count?: number }>;
    value: T;
    onChange: (next: T) => void;
    label: string;
    className?: string;
}) {
    return (
        <div
            role="tablist"
            aria-label={label}
            className={`no-scrollbar -mx-3 flex gap-5 overflow-x-auto border-b border-border-subtle px-3 sm:mx-0 sm:px-0 ${className}`}
        >
            {tabs.map((tab) => {
                const active = tab.key === value;
                return (
                    <button
                        key={tab.key}
                        type="button"
                        role="tab"
                        aria-selected={active}
                        onClick={() => onChange(tab.key)}
                        className={`relative -mb-px inline-flex h-10 shrink-0 items-center gap-1.5 border-b-2 text-[13px] font-medium whitespace-nowrap transition-colors ${
                            active
                                ? "border-navy text-text-primary"
                                : "border-transparent text-text-muted hover:text-text-primary"
                        }`}
                    >
                        {tab.label}
                        {typeof tab.count === "number" && (
                            <span
                                className={`rounded-md px-1.5 py-px text-[11px] tabular-nums ${
                                    active
                                        ? "bg-navy/[0.07] text-navy"
                                        : "bg-surface-muted text-text-muted"
                                }`}
                            >
                                {tab.count}
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

/**
 * Tooltip bahasa sederhana yang ramah HP dan desktop (klik/tap untuk buka/tutup,
 * aman tidak terpotong di tepi layar).
 */
export function InfoTip({
    text,
    label = "Penjelasan istilah",
}: {
    text: string;
    label?: string;
}) {
    const [open, setOpen] = useState(false);
    const wrapRef = useRef<HTMLSpanElement | null>(null);

    useEffect(() => {
        if (!open) return;
        const onDown = (e: MouseEvent) => {
            if (
                wrapRef.current &&
                !wrapRef.current.contains(e.target as Node)
            ) {
                setOpen(false);
            }
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") setOpen(false);
        };
        document.addEventListener("mousedown", onDown);
        document.addEventListener("keydown", onKey);
        return () => {
            document.removeEventListener("mousedown", onDown);
            document.removeEventListener("keydown", onKey);
        };
    }, [open]);

    return (
        <span
            ref={wrapRef}
            className="relative inline-flex items-center align-middle"
        >
            <button
                type="button"
                aria-label={label}
                aria-expanded={open}
                onClick={(e) => {
                    e.stopPropagation();
                    setOpen((v) => !v);
                }}
                className="ml-1 inline-flex h-4 w-4 items-center justify-center rounded-full text-text-muted transition-colors hover:bg-surface-muted hover:text-navy"
            >
                <HelpCircle className="h-3.5 w-3.5" />
            </button>
            {open && (
                <span
                    role="tooltip"
                    className="fixed inset-x-4 bottom-24 z-[65] rounded-xl border border-border-subtle bg-slate-900 px-3.5 py-2.5 text-left text-xs leading-relaxed font-normal text-white shadow-xl sm:absolute sm:inset-x-auto sm:bottom-full sm:left-1/2 sm:mb-2 sm:w-64 sm:max-w-[calc(100vw-2rem)] sm:-translate-x-1/2 sm:px-3 sm:py-2 sm:text-[11px]"
                >
                    {text}
                </span>
            )}
        </span>
    );
}

const ROLE_CHECKLIST: Record<
    "administrator" | "owner" | "karyawan",
    {
        heading: string;
        subtitle: string;
        items: Array<{ title: string; hint: string; href: string }>;
    }
> = {
    administrator: {
        heading: "Panduan Cepat Administrator",
        subtitle:
            "3 langkah utama memastikan semua jalur API, token, dan backup selalu sehat.",
        items: [
            {
                title: "Uji Semua Jalur dan Token AI",
                hint: "Jalankan diagnostik 1-klik, cek durasi token TikTok/Shopee, dan backup DB.",
                href: "/admin/tokens",
            },
            {
                title: "Cek Koneksi Toko Online",
                hint: "Pastikan Website junso.id, TikTok Shop, dan Shopee terhubung.",
                href: "/channels",
            },
            {
                title: "Atur Alert Telegram dan Kuota AI",
                hint: "Aktifkan notifikasi gangguan otomatis dan batas token AI harian.",
                href: "/settings",
            },
        ],
    },
    owner: {
        heading: "Panduan Cepat Owner",
        subtitle:
            "Maksimalkan laporan profit riil, prediksi restock, dan laporan eksekutif PDF.",
        items: [
            {
                title: "Lengkapi HPP dan Rekonsiliasi TikTok",
                hint: "Isi modal SKU dan tarik potongan asli statement TikTok Finance.",
                href: "/finance",
            },
            {
                title: "Cek Prediksi Stok Habis (Restock)",
                hint: "Lihat saran PO maklon 45 hari berdasarkan kecepatan jual riil.",
                href: "/warehouse",
            },
            {
                title: "Cetak Laporan Eksekutif PDF",
                hint: "Ringkasan omzet, laba bersih, top produk dan stok siap rapat.",
                href: "/reports/executive-print",
            },
        ],
    },
    karyawan: {
        heading: "Panduan Kerja Cepat Tim Operasional",
        subtitle:
            "Alur harian anti salah kirim dan jaga repeat order pelanggan skincare.",
        items: [
            {
                title: "Cek Packing dan Cetak Packing Slip",
                hint: "Gunakan scanner barcode/SKU sebelum buat resi pesanan siap kemas.",
                href: "/orders?status=ready_to_ship",
            },
            {
                title: "Follow-Up Repeat Order via WA",
                hint: "Sapa pelanggan 30–90 hari terakhir dengan pesan otomatis 1 klik.",
                href: "/customers?segment=repeat_due",
            },
            {
                title: "Pantau Tugas Harian (NOT)",
                hint: "Periksa instruksi Owner dan kirim bukti kerja langsung di chat NOT.",
                href: "/tasks",
            },
        ],
    },
};

/** Kartu checklist panduan cepat per peran (bisa ditutup, tersimpan di browser). */
export function RoleOnboardingChecklist({
    role,
}: {
    role: "administrator" | "owner" | "karyawan";
}) {
    const storageKey = `junso.onboarding.dismissed.${role}`;
    const [dismissed, setDismissed] = useState(true);

    useEffect(() => {
        setDismissed(window.localStorage.getItem(storageKey) === "1");
    }, [storageKey]);

    if (dismissed) {
        return null;
    }

    const cfg = ROLE_CHECKLIST[role];

    return (
        <section className="rounded-2xl border border-navy/15 bg-gradient-to-br from-navy/[0.03] via-surface to-surface p-4 shadow-xs">
            <div className="flex items-start justify-between gap-3">
                <div className="flex items-start gap-2.5">
                    <span className="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-navy text-white">
                        <Sparkles className="h-3.5 w-3.5" />
                    </span>
                    <div>
                        <h2 className="text-sm font-semibold text-text-primary">
                            {cfg.heading}
                        </h2>
                        <p className="text-xs text-text-muted">
                            {cfg.subtitle} · Tekan{" "}
                            <kbd className="rounded border border-border-subtle bg-surface px-1 py-0.5 font-mono text-[10px] font-semibold text-navy">
                                Ctrl+K
                            </kbd>{" "}
                            kapan saja untuk loncat menu cepat.
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    onClick={() => {
                        window.localStorage.setItem(storageKey, "1");
                        setDismissed(true);
                    }}
                    title="Sembunyikan panduan ini"
                    aria-label="Sembunyikan panduan"
                    className="rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                >
                    <X className="h-4 w-4" />
                </button>
            </div>
            <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-3">
                {cfg.items.map((item, idx) => (
                    <Link
                        key={item.href}
                        href={item.href}
                        className="group flex items-start gap-2.5 rounded-xl border border-border-subtle bg-surface p-3 transition-colors hover:border-navy/40 hover:bg-surface-muted/40"
                    >
                        <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-navy/60 group-hover:text-navy" />
                        <div className="min-w-0">
                            <p className="text-xs font-semibold text-text-primary group-hover:text-navy">
                                {idx + 1}. {item.title}
                            </p>
                            <p className="mt-0.5 text-[11px] leading-snug text-text-muted">
                                {item.hint}
                            </p>
                        </div>
                    </Link>
                ))}
            </div>
        </section>
    );
}
