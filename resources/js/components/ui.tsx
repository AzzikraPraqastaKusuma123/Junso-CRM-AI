import { Link } from "@inertiajs/react";
import {
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    HelpCircle,
    X,
} from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { safeLocalGet, safeLocalSet } from "@/lib/safe-storage";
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
                    className={`inline-flex h-11 min-w-11 items-center justify-center rounded-lg border px-2.5 text-[14px] font-medium tabular-nums transition-colors duration-150 sm:h-8 sm:min-w-8 sm:text-[13px] ${
                        link.active
                            ? "border-navy bg-navy text-white"
                            : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-text-primary"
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
    description: _description,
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
    void _description;
    return (
        <div className="junso-page-header flex flex-wrap items-end justify-between gap-x-6 gap-y-3 pb-1">
            <div className="min-w-[min(100%,18rem)] flex-1">
                {backHref && (
                    <Link
                        href={backHref}
                        className="mb-1.5 inline-flex items-center gap-1 text-[13px] font-medium text-text-muted transition-colors duration-150 hover:text-navy"
                    >
                        <ChevronLeft className="h-4 w-4" />
                        {backLabel || "Kembali"}
                    </Link>
                )}
                {context && (
                    <p className="mb-0.5 text-[11.5px] font-medium text-text-muted">
                        {context}
                    </p>
                )}
                <h1 className="break-words [overflow-wrap:anywhere] text-[18px] leading-[1.25] font-semibold tracking-[-0.02em] text-text-primary sm:text-[21px]">
                    {title}
                </h1>
            </div>
            {actions && (
                // HP: tombol tetap proporsional dan mudah disentuh; desktop: rata kanan dan turun rapi bila sempit.
                <div className="junso-page-actions flex w-full flex-wrap items-center gap-2 sm:w-auto sm:max-w-full sm:*:shrink-0">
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

    return (
        <section className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
            {heading && (
                <p className="border-b border-border-subtle px-4 py-2 text-[12px] font-medium text-text-muted">
                    {heading}
                </p>
            )}
            <div
                className={`grid gap-px bg-border-subtle ${gridCols}`}
            >
                {steps.map((item) => {
                    const interactive = !!(item.onClick || item.href);
                    const hasCount = typeof item.count === "number";
                    const isAlert =
                        item.tone === "amber" &&
                        hasCount &&
                        (item.count ?? 0) > 0;
                    const inner = (
                        <div
                            className={`group flex h-full items-center justify-between gap-2 px-3.5 py-2.5 transition-colors duration-150 ${
                                isAlert
                                    ? "bg-[#FFFBEB] hover:bg-amber-50"
                                    : "bg-surface hover:bg-surface-muted/60"
                            } ${interactive ? "cursor-pointer" : ""}`}
                        >
                            <div className="flex min-w-0 items-center gap-2.5">
                                <span
                                    className={`flex h-5 w-5 shrink-0 items-center justify-center rounded border text-[11px] font-semibold tabular-nums ${
                                        isAlert
                                            ? "border-amber-300 bg-surface text-amber-800"
                                            : "border-border-subtle bg-surface-muted text-text-secondary"
                                    }`}
                                >
                                    {item.step}
                                </span>
                                <div className="min-w-0">
                                    <p className="line-clamp-2 text-[12.5px] leading-snug font-medium text-text-primary group-hover:text-navy sm:text-[13px]">
                                        {item.title}
                                    </p>
                                    {hasCount && item.countLabel && (
                                        <p
                                            className={`mt-0.5 text-[11.5px] tabular-nums ${
                                                isAlert
                                                    ? "font-medium text-amber-800"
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
                                <ChevronRight className="h-4 w-4 shrink-0 text-text-muted transition-colors duration-150 group-hover:text-navy" />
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
            className={`min-w-0 rounded-[10px] border border-border-subtle bg-surface p-3.5 sm:p-4 lg:p-5 ${className}`}
        >
            <div className="mb-3 flex flex-wrap items-start justify-between gap-2.5">
                <div className="min-w-0">
                    <h2 className="text-[14.5px] leading-snug font-semibold tracking-[-0.015em] text-text-primary sm:text-[15px]">
                        {title}
                    </h2>
                    {subtitle && (
                        <p className="mt-0.5 text-[12px] leading-snug text-text-muted">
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
 * Kelas tombol bersama: proporsional, rapi, mudah disentuh di HP (40px) dan ringkas di desktop (32px).
 */
const btnBase =
    "inline-flex min-h-[40px] max-w-full items-center justify-center gap-1.5 rounded-lg px-3 py-1.5 text-center text-[13px] leading-tight font-medium transition-colors duration-150 disabled:pointer-events-none disabled:opacity-50 sm:min-h-0 sm:h-8 sm:py-0 sm:px-3 sm:text-[12.5px] sm:whitespace-nowrap [&_svg]:h-3.5 [&_svg]:w-3.5 [&_svg]:shrink-0";

export const btn = {
    primary: `${btnBase} bg-navy text-white hover:bg-navy-hover`,
    secondary: `${btnBase} border border-border-subtle bg-surface text-text-primary hover:border-navy/35 hover:bg-surface-muted/70`,
    ghost: `${btnBase} text-text-secondary hover:bg-surface-muted hover:text-text-primary`,
    danger: `${btnBase} border border-danger/30 bg-surface text-danger hover:bg-rose-50`,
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
    const dense = options.length >= 4;
    return (
        <div
            role="radiogroup"
            aria-label={label}
            className={`no-scrollbar h-9 max-w-full overflow-x-auto rounded-lg border border-border-subtle bg-surface-muted p-0.5 sm:h-8 ${
                stretch && !dense
                    ? "flex w-full *:flex-1 max-sm:*:px-1.5 max-sm:*:text-[12px] sm:inline-flex sm:w-auto sm:*:flex-none"
                    : dense
                      ? "flex w-full sm:inline-flex sm:w-auto"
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
                        className={`shrink-0 rounded-[6px] font-medium whitespace-nowrap transition-colors duration-150 ${
                            dense
                                ? "px-2.5 text-[12px] sm:px-2.5 sm:text-[12.5px]"
                                : "px-2.5 text-[12.5px]"
                        } ${
                            active
                                ? "border border-border-subtle bg-surface text-text-primary"
                                : "border border-transparent text-text-muted hover:text-text-primary"
                        }`}
                    >
                        {opt.label}
                    </button>
                );
            })}
        </div>
    );
}

/** Tab bagian halaman: garis bawah minimalis dengan active indicator navy yang tegas. */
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
            className={`no-scrollbar -mx-3 flex gap-5 overflow-x-auto border-b border-border-subtle px-3 min-[360px]:-mx-4 min-[360px]:gap-6 min-[360px]:px-4 sm:mx-0 sm:px-0 ${className}`}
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
                        className={`relative -mb-px inline-flex min-h-[40px] shrink-0 items-center gap-1.5 border-b-2 text-[13px] whitespace-nowrap transition-colors duration-150 sm:min-h-0 sm:h-9 sm:text-[13px] ${
                            active
                                ? "border-navy font-semibold text-navy"
                                : "border-transparent font-medium text-text-muted hover:border-border-subtle hover:text-text-primary"
                        }`}
                    >
                        {tab.label}
                        {typeof tab.count === "number" && (
                            <span
                                className={`rounded px-1.5 py-px text-[11px] font-medium tabular-nums ${
                                    active
                                        ? "bg-navy/[0.08] text-navy"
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
                className="ml-0.5 inline-flex h-8 w-8 -my-2 items-center justify-center rounded-full text-text-muted transition-colors hover:bg-surface-muted hover:text-navy sm:ml-1 sm:my-0 sm:h-5 sm:w-5"
            >
                <HelpCircle className="h-3.5 w-3.5" />
            </button>
            {open && (
                <span
                    role="tooltip"
                    className="fixed inset-x-4 bottom-[calc(5.75rem+env(safe-area-inset-bottom))] z-[65] rounded-xl border border-border-subtle bg-slate-900 px-3.5 py-2.5 text-left text-xs leading-relaxed font-normal text-white shadow-xl sm:absolute sm:inset-x-auto sm:bottom-full sm:left-1/2 sm:mb-2 sm:w-64 sm:max-w-[calc(100vw-2rem)] sm:-translate-x-1/2 sm:px-3 sm:py-2 sm:text-[11px]"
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
        heading: "Mulai dari sini",
        subtitle:
            "Tiga langkah menjaga jalur API, token, dan cadangan tetap sehat.",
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
        heading: "Mulai dari sini",
        subtitle:
            "Tiga langkah untuk laba riil, prediksi stok, dan laporan eksekutif.",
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
        heading: "Mulai dari sini",
        subtitle:
            "Alur harian: packing, follow-up pelanggan, dan tugas NOT.",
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
        setDismissed(safeLocalGet(storageKey) === "1");
    }, [storageKey]);

    if (dismissed) {
        return null;
    }

    const cfg = ROLE_CHECKLIST[role];

    return (
        <section className="rounded-[10px] border border-border-subtle bg-surface p-4 sm:p-5">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 className="text-[15px] font-semibold text-text-primary">
                        {cfg.heading}
                    </h2>
                    <p className="mt-0.5 text-[13px] text-text-muted">
                        {cfg.subtitle}
                    </p>
                </div>
                <button
                    type="button"
                    onClick={() => {
                        safeLocalSet(storageKey, "1");
                        setDismissed(true);
                    }}
                    title="Sembunyikan panduan ini"
                    aria-label="Sembunyikan panduan"
                    className="inline-flex h-8 w-8 items-center justify-center rounded-lg text-text-muted transition-colors duration-150 hover:bg-surface-muted hover:text-text-primary"
                >
                    <X className="h-4 w-4" />
                </button>
            </div>
            <div className="mt-3.5 grid grid-cols-1 divide-y divide-border-subtle overflow-hidden rounded-lg border border-border-subtle sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                {cfg.items.map((item, idx) => (
                    <Link
                        key={item.href}
                        href={item.href}
                        className="group flex items-start gap-2.5 bg-surface p-3.5 transition-colors duration-150 hover:bg-surface-muted/60"
                    >
                        <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-text-muted transition-colors duration-150 group-hover:text-navy" />
                        <div className="min-w-0">
                            <p className="text-[13px] font-semibold text-text-primary group-hover:text-navy">
                                {idx + 1}. {item.title}
                            </p>
                            <p className="mt-0.5 text-[12px] leading-snug text-text-muted">
                                {item.hint}
                            </p>
                        </div>
                    </Link>
                ))}
            </div>
        </section>
    );
}
