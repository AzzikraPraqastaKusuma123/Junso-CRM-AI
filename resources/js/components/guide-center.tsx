import { router } from "@inertiajs/react";
import {
    ArrowRight,
    CheckCircle2,
    Compass,
    MousePointerClick,
    PartyPopper,
    Rocket,
    Search,
    Sparkles,
    X,
} from "lucide-react";
import { useEffect, useMemo, useRef, useState } from "react";
import { createPortal } from "react-dom";
import {
    categoriesFor,
    featureHref,
    featureSummary,
    FIRST_STEPS,
    type GuideFeature,
} from "@/lib/feature-guide";
import type { TourRole } from "@/lib/page-tours";
import {
    LATEST_RELEASE,
    RELEASES,
    releaseItemsFor,
    type ReleaseItem,
} from "@/lib/release-notes";

/**
 * Pusat Panduan: penjelasan semua fitur sesuai peran, langkah pertama untuk akun baru,
 * dan catatan Yang baru untuk setiap versi yang diunggah ke hosting.
 */

export type GuideTab = "mulai" | "fitur" | "baru";

const ROLE_TEXT: Record<TourRole, string> = {
    owner: "Sebagai Owner, Anda melihat semua data bisnis termasuk Keuangan dan HPP, mengirim NOT ke tim, dan menyetujui hasil kerja mereka.",
    administrator:
        "Sebagai Administrator, Anda menjaga sistem tetap sehat: koneksi toko, kunci API, akun dan izin tim, serta cadangan data.",
    karyawan:
        "Sebagai Karyawan, Anda mengerjakan NOT dari Owner, mengurus pesanan, stok, konten, dan affiliate sesuai izin akun Anda.",
};

const TAG_STYLE: Record<NonNullable<ReleaseItem["tag"]>, string> = {
    Baru: "bg-emerald-50 text-emerald-700 ring-emerald-200",
    "Lebih baik": "bg-blue-50 text-blue-700 ring-blue-200",
    Perbaikan: "bg-amber-50 text-amber-800 ring-amber-200",
};

type Props = {
    tab: GuideTab;
    role: TourRole;
    roleLabel: string;
    userName: string;
    /** Dibuka otomatis untuk akun baru: sapaan selamat datang. */
    welcome: boolean;
    onClose: () => void;
    onStartCommonTour: () => void;
    onStartPageTour: (href: string) => void;
};

export function GuideCenter({
    tab: initialTab,
    role,
    roleLabel,
    userName,
    welcome,
    onClose,
    onStartCommonTour,
    onStartPageTour,
}: Props) {
    const [tab, setTab] = useState<GuideTab>(initialTab);
    const [query, setQuery] = useState("");
    const [category, setCategory] = useState<string>("semua");
    const bodyRef = useRef<HTMLDivElement>(null);
    const categories = useMemo(() => categoriesFor(role), [role]);
    const featureCount = categories.reduce((n, c) => n + c.features.length, 0);
    const firstName = userName.trim().split(/\s+/)[0] || userName;

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => e.key === "Escape" && onClose();
        window.addEventListener("keydown", onKey);
        const prev = document.body.style.overflow;
        document.body.style.overflow = "hidden";
        return () => {
            window.removeEventListener("keydown", onKey);
            document.body.style.overflow = prev;
        };
    }, [onClose]);

    useEffect(() => {
        bodyRef.current?.scrollTo({ top: 0 });
    }, [tab, category]);

    const visibleCategories = useMemo(() => {
        const q = query.trim().toLowerCase();
        return categories
            .filter((c) => category === "semua" || c.key === category)
            .map((c) => ({
                ...c,
                features: q
                    ? c.features.filter((f) =>
                          [f.name, featureSummary(f, role), ...f.points]
                              .join(" ")
                              .toLowerCase()
                              .includes(q),
                      )
                    : c.features,
            }))
            .filter((c) => c.features.length > 0);
    }, [categories, category, query, role]);

    const go = (href: string) => {
        onClose();
        router.visit(href);
    };

    const tabs: { key: GuideTab; label: string }[] = [
        { key: "mulai", label: "Mulai di sini" },
        { key: "fitur", label: `Semua fitur (${featureCount})` },
        { key: "baru", label: "Yang baru" },
    ];

    return createPortal(
        <div
            className="fixed inset-0 z-[990] flex items-stretch justify-center bg-[rgba(11,17,32,0.55)] sm:items-center sm:p-6"
            onMouseDown={(e) => e.target === e.currentTarget && onClose()}
        >
            <div
                role="dialog"
                aria-modal="true"
                aria-labelledby="guide-center-title"
                className="flex h-full w-full flex-col overflow-hidden bg-surface shadow-2xl sm:h-[88dvh] sm:max-w-4xl sm:rounded-2xl"
            >
                <header className="pt-safe relative shrink-0 bg-navy px-5 pb-0 text-white sm:px-7">
                    <div className="pointer-events-none absolute -top-16 -right-10 h-48 w-48 rounded-full bg-amber-400/20 blur-3xl" />
                    <div className="relative flex items-start justify-between gap-3 pt-4 sm:pt-6">
                        <div className="flex items-center gap-3">
                            <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-white/10 ring-1 ring-white/20">
                                <Compass className="h-5 w-5 text-amber-300" />
                            </span>
                            <div>
                                <h2
                                    id="guide-center-title"
                                    className="text-[18px] font-semibold sm:text-[20px]"
                                >
                                    Pusat Panduan
                                </h2>
                                <p className="text-[12.5px] text-white/70">
                                    {featureCount} fitur untuk akun {roleLabel}
                                </p>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={onClose}
                            aria-label="Tutup Pusat Panduan"
                            className="rounded-lg p-2 text-white/70 transition-colors hover:bg-white/10 hover:text-white"
                        >
                            <X className="h-5 w-5" />
                        </button>
                    </div>
                    <nav
                        role="tablist"
                        aria-label="Bagian Pusat Panduan"
                        className="relative mt-5 -mb-px flex gap-1 overflow-x-auto"
                    >
                        {tabs.map((t) => (
                            <button
                                key={t.key}
                                type="button"
                                role="tab"
                                aria-selected={tab === t.key}
                                onClick={() => setTab(t.key)}
                                className={`shrink-0 rounded-t-lg px-3.5 py-2.5 text-[13px] font-medium transition-colors ${
                                    tab === t.key
                                        ? "bg-surface text-navy"
                                        : "text-white/75 hover:bg-white/10 hover:text-white"
                                }`}
                            >
                                {t.label}
                                {t.key === "baru" && LATEST_RELEASE && (
                                    <span className="ml-1.5 hidden rounded-full bg-amber-400 px-1.5 py-0.5 text-[10px] font-semibold text-navy sm:inline">
                                        {LATEST_RELEASE.version}
                                    </span>
                                )}
                            </button>
                        ))}
                    </nav>
                </header>

                <div
                    ref={bodyRef}
                    className="min-h-0 flex-1 overflow-y-auto px-5 py-5 sm:px-7 sm:py-6"
                >
                    {tab === "mulai" && (
                        <div className="space-y-6">
                            <section className="rounded-2xl border border-border-subtle bg-gradient-to-br from-amber-50 via-surface to-blue-50 p-5 sm:p-6">
                                <p className="inline-flex items-center gap-1.5 text-[12px] font-semibold tracking-wide text-amber-700 uppercase">
                                    {welcome ? (
                                        <PartyPopper className="h-4 w-4" />
                                    ) : (
                                        <Sparkles className="h-4 w-4" />
                                    )}
                                    {welcome ? "Akun baru" : "Panduan"}
                                </p>
                                <h3 className="mt-2 text-[20px] font-semibold text-text-primary sm:text-[22px]">
                                    {welcome
                                        ? `Selamat datang di CRM Junso, ${firstName}`
                                        : `Halo, ${firstName}`}
                                </h3>
                                <p className="mt-2 max-w-2xl text-[13.5px] leading-relaxed text-text-secondary">
                                    CRM Junso menyatukan pesanan semua toko,
                                    stok, NOT tim, konten, affiliate, dan AI
                                    asisten di satu tempat, di komputer maupun
                                    di aplikasi HP. {ROLE_TEXT[role]}
                                </p>
                                <div className="mt-4 flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={onStartCommonTour}
                                        className="inline-flex h-10 items-center gap-2 rounded-lg bg-navy px-4 text-[13.5px] font-medium text-white transition-colors hover:bg-navy-hover"
                                    >
                                        <MousePointerClick className="h-4 w-4" />{" "}
                                        Mulai tur menu
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setTab("fitur")}
                                        className="inline-flex h-10 items-center gap-2 rounded-lg border border-border-subtle bg-surface px-4 text-[13.5px] font-medium text-text-primary transition-colors hover:bg-surface-muted"
                                    >
                                        Lihat semua fitur{" "}
                                        <ArrowRight className="h-4 w-4" />
                                    </button>
                                </div>
                            </section>

                            <section>
                                <h3 className="flex items-center gap-2 text-[14px] font-semibold text-text-primary">
                                    <Rocket className="h-4 w-4 text-amber-500" />{" "}
                                    Tiga langkah pertama
                                </h3>
                                <ol className="mt-3 grid gap-3 sm:grid-cols-3">
                                    {FIRST_STEPS[role].map((s, i) => (
                                        <li
                                            key={s.title}
                                            className="flex flex-col rounded-xl border border-border-subtle bg-surface p-4"
                                        >
                                            <span className="flex h-7 w-7 items-center justify-center rounded-full bg-navy text-[12px] font-semibold text-white">
                                                {i + 1}
                                            </span>
                                            <p className="mt-3 text-[13.5px] font-semibold text-text-primary">
                                                {s.title}
                                            </p>
                                            <p className="mt-1 flex-1 text-[12.5px] leading-relaxed text-text-muted">
                                                {s.body}
                                            </p>
                                            {s.href && (
                                                <button
                                                    type="button"
                                                    onClick={() => go(s.href!)}
                                                    className="mt-3 inline-flex items-center gap-1 self-start text-[12.5px] font-medium text-navy hover:underline"
                                                >
                                                    Buka{" "}
                                                    <ArrowRight className="h-3.5 w-3.5" />
                                                </button>
                                            )}
                                        </li>
                                    ))}
                                </ol>
                            </section>

                            <section>
                                <h3 className="text-[14px] font-semibold text-text-primary">
                                    Kelompok fitur untuk Anda
                                </h3>
                                <div className="mt-3 grid gap-2 sm:grid-cols-2">
                                    {categories.map((c) => (
                                        <button
                                            key={c.key}
                                            type="button"
                                            onClick={() => {
                                                setCategory(c.key);
                                                setTab("fitur");
                                            }}
                                            className="flex items-center gap-3 rounded-xl border border-border-subtle p-3 text-left transition-colors hover:bg-surface-muted"
                                        >
                                            <span
                                                className={`flex h-9 w-9 shrink-0 items-center justify-center rounded-lg ${c.tone}`}
                                            >
                                                {(() => {
                                                    const Icon =
                                                        c.features[0].icon;
                                                    return (
                                                        <Icon className="h-4 w-4" />
                                                    );
                                                })()}
                                            </span>
                                            <span className="min-w-0 flex-1">
                                                <span className="block text-[13px] font-semibold text-text-primary">
                                                    {c.title}
                                                </span>
                                                <span className="block truncate text-[12px] text-text-muted">
                                                    {c.features
                                                        .map((f) => f.name)
                                                        .join(", ")}
                                                </span>
                                            </span>
                                            <span className="text-[12px] text-text-muted">
                                                {c.features.length}
                                            </span>
                                        </button>
                                    ))}
                                </div>
                            </section>

                            <p className="rounded-lg bg-surface-muted px-4 py-3 text-[12.5px] leading-relaxed text-text-muted">
                                Penjelasan ini muncul otomatis sekali saja. Buka
                                lagi kapan saja lewat tombol Panduan di bilah
                                atas.
                            </p>
                        </div>
                    )}

                    {tab === "fitur" && (
                        <div>
                            <div className="sticky -top-5 z-10 -mx-5 bg-surface px-5 pt-0 pb-3 sm:-top-6 sm:-mx-7 sm:px-7">
                                <label className="relative block">
                                    <Search className="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-text-muted" />
                                    <input
                                        type="search"
                                        value={query}
                                        onChange={(e) =>
                                            setQuery(e.target.value)
                                        }
                                        placeholder="Cari fitur, misalnya stok, QC, atau laba"
                                        aria-label="Cari fitur"
                                        className="h-10 w-full rounded-lg border border-border-subtle bg-surface pr-3 pl-9 text-[13.5px] outline-none focus:border-navy"
                                    />
                                </label>
                                <div className="mt-3 flex gap-1.5 overflow-x-auto pb-1">
                                    {[
                                        { key: "semua", title: "Semua" },
                                        ...categories,
                                    ].map((c) => (
                                        <button
                                            key={c.key}
                                            type="button"
                                            onClick={() => setCategory(c.key)}
                                            className={`shrink-0 rounded-full px-3 py-1.5 text-[12px] font-medium transition-colors ${
                                                category === c.key
                                                    ? "bg-navy text-white"
                                                    : "bg-surface-muted text-text-secondary hover:text-text-primary"
                                            }`}
                                        >
                                            {c.title}
                                        </button>
                                    ))}
                                </div>
                            </div>

                            {visibleCategories.length === 0 && (
                                <p className="py-12 text-center text-[13px] text-text-muted">
                                    Tidak ada fitur yang cocok dengan pencarian
                                    ini.
                                </p>
                            )}

                            <div className="space-y-7">
                                {visibleCategories.map((c) => (
                                    <section key={c.key}>
                                        <h3 className="text-[15px] font-semibold text-text-primary">
                                            {c.title}
                                        </h3>
                                        <p className="text-[12.5px] text-text-muted">
                                            {c.description}
                                        </p>
                                        <div className="mt-3 grid gap-3 sm:grid-cols-2">
                                            {c.features.map((f) => (
                                                <FeatureCard
                                                    key={f.key}
                                                    feature={f}
                                                    role={role}
                                                    tone={c.tone}
                                                    onOpen={go}
                                                    onTour={(href) => {
                                                        onClose();
                                                        onStartPageTour(href);
                                                    }}
                                                />
                                            ))}
                                        </div>
                                    </section>
                                ))}
                            </div>
                        </div>
                    )}

                    {tab === "baru" && (
                        <div className="space-y-8">
                            {RELEASES.map((release, ri) => {
                                const items = releaseItemsFor(release, role);
                                if (items.length === 0) return null;
                                return (
                                    <section key={release.version}>
                                        <div
                                            className={
                                                ri === 0
                                                    ? "rounded-2xl bg-gradient-to-br from-navy to-[#1c2a6b] p-5 text-white sm:p-6"
                                                    : ""
                                            }
                                        >
                                            <p
                                                className={`text-[12px] font-semibold tracking-wide uppercase ${ri === 0 ? "text-amber-300" : "text-text-muted"}`}
                                            >
                                                Versi {release.version} ·{" "}
                                                {release.date}
                                            </p>
                                            <h3
                                                className={`mt-1.5 text-[18px] font-semibold ${ri === 0 ? "" : "text-text-primary"}`}
                                            >
                                                {release.title}
                                            </h3>
                                            <p
                                                className={`mt-1.5 text-[13px] leading-relaxed ${ri === 0 ? "text-white/80" : "text-text-muted"}`}
                                            >
                                                {release.summary}
                                            </p>
                                        </div>
                                        <ul className="mt-4 space-y-2.5">
                                            {items.map((item) => (
                                                <li
                                                    key={item.title}
                                                    className="flex gap-3 rounded-xl border border-border-subtle p-4"
                                                >
                                                    <CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0 text-emerald-600" />
                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex flex-wrap items-center gap-2">
                                                            <p className="text-[13.5px] font-semibold text-text-primary">
                                                                {item.title}
                                                            </p>
                                                            {item.tag && (
                                                                <span
                                                                    className={`rounded-full px-2 py-0.5 text-[10.5px] font-semibold ring-1 ${TAG_STYLE[item.tag]}`}
                                                                >
                                                                    {item.tag}
                                                                </span>
                                                            )}
                                                        </div>
                                                        <p className="mt-1 text-[12.5px] leading-relaxed text-text-muted">
                                                            {item.body}
                                                        </p>
                                                        {item.href && (
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    go(
                                                                        item.href!,
                                                                    )
                                                                }
                                                                className="mt-2 inline-flex items-center gap-1 text-[12.5px] font-medium text-navy hover:underline"
                                                            >
                                                                Coba sekarang{" "}
                                                                <ArrowRight className="h-3.5 w-3.5" />
                                                            </button>
                                                        )}
                                                    </div>
                                                </li>
                                            ))}
                                        </ul>
                                    </section>
                                );
                            })}
                        </div>
                    )}
                </div>
            </div>
        </div>,
        document.body,
    );
}

function FeatureCard({
    feature,
    role,
    tone,
    onOpen,
    onTour,
}: {
    feature: GuideFeature;
    role: TourRole;
    tone: string;
    onOpen: (href: string) => void;
    onTour: (href: string) => void;
}) {
    const Icon = feature.icon;
    const href = featureHref(feature, role);
    return (
        <article className="flex flex-col rounded-xl border border-border-subtle bg-surface p-4 transition-shadow hover:shadow-md">
            <div className="flex items-start gap-3">
                <span
                    className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-xl ${tone}`}
                >
                    <Icon className="h-5 w-5" />
                </span>
                <div className="min-w-0">
                    <h4 className="text-[14px] font-semibold text-text-primary">
                        {feature.name}
                    </h4>
                    <p className="mt-0.5 text-[12.5px] leading-relaxed text-text-muted">
                        {featureSummary(feature, role)}
                    </p>
                </div>
            </div>
            <ul className="mt-3 flex-1 space-y-1.5">
                {feature.points.map((p) => (
                    <li
                        key={p}
                        className="flex gap-2 text-[12.5px] leading-relaxed text-text-secondary"
                    >
                        <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 shrink-0 text-emerald-600" />
                        <span>{p}</span>
                    </li>
                ))}
            </ul>
            {href && (
                <div className="mt-4 flex gap-2">
                    <button
                        type="button"
                        onClick={() => onOpen(href)}
                        className="inline-flex h-9 flex-1 items-center justify-center gap-1.5 rounded-lg bg-navy px-3 text-[12.5px] font-medium text-white transition-colors hover:bg-navy-hover"
                    >
                        Buka halaman <ArrowRight className="h-3.5 w-3.5" />
                    </button>
                    <button
                        type="button"
                        onClick={() => onTour(href)}
                        className="inline-flex h-9 items-center justify-center gap-1.5 rounded-lg border border-border-subtle px-3 text-[12.5px] font-medium text-text-primary transition-colors hover:bg-surface-muted"
                    >
                        <MousePointerClick className="h-3.5 w-3.5" /> Tur
                    </button>
                </div>
            )}
        </article>
    );
}
