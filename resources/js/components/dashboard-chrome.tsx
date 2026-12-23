import { Link } from "@inertiajs/react";
import { ArrowDownRight, ArrowUpRight, ChevronRight } from "lucide-react";
import type { ReactNode } from "react";
import { formatGrowth } from "@/lib/format";

export type DashboardKpiItem = {
    key: string;
    label: string;
    value: string;
    hint?: string;
    growth?: number | null;
    href?: string;
    tone?: "default" | "positive" | "warning" | "danger";
};

/**
 * Strip 4 KPI utama bergaya tenang dan presisi (tanpa kotak ikon warna-warni).
 * Memakai satu permukaan kartu putih bersih dengan garis pembatas tipis.
 */
export function DashboardKpiStrip({
    items,
    ariaLabel = "Indikator utama",
}: {
    items: DashboardKpiItem[];
    ariaLabel?: string;
}) {
    const valueTone = (tone: DashboardKpiItem["tone"]): string => {
        switch (tone) {
            case "positive":
                return "text-emerald-700";
            case "warning":
                return "text-amber-700";
            case "danger":
                return "text-rose-700";
            default:
                return "text-text-primary";
        }
    };

    const colsClass =
        items.length === 3
            ? "grid-cols-1 sm:grid-cols-3"
            : "grid-cols-2 lg:grid-cols-4";

    return (
        <section
            aria-label={ariaLabel}
            className="overflow-hidden rounded-xl border border-border-subtle bg-surface shadow-[0_1px_2px_rgba(15,23,42,0.03)]"
        >
            <div
                className={`grid divide-y divide-border-subtle sm:divide-x lg:divide-y-0 ${colsClass}`}
            >
                {items.map((item) => {
                    const inner = (
                        <div className="flex h-full min-w-0 flex-col justify-between px-4 py-3.5 sm:px-5 sm:py-4">
                            <div className="flex items-center justify-between gap-2">
                                <p className="truncate text-[12px] font-medium text-text-muted">
                                    {item.label}
                                </p>
                                {item.href && (
                                    <ChevronRight className="h-3.5 w-3.5 shrink-0 text-text-muted/60 transition-transform group-hover:translate-x-0.5 group-hover:text-navy" />
                                )}
                            </div>
                            <div className="mt-1.5 flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                <p
                                    className={`break-words text-[18px] leading-snug font-semibold tracking-tight tabular-nums sm:text-[22px] ${valueTone(item.tone)}`}
                                >
                                    {item.value}
                                </p>
                                {item.growth !== null &&
                                    item.growth !== undefined && (
                                        <KpiDelta value={item.growth} />
                                    )}
                            </div>
                            {item.hint && (
                                <p className="mt-1 truncate text-[11.5px] text-text-muted tabular-nums">
                                    {item.hint}
                                </p>
                            )}
                        </div>
                    );

                    if (item.href) {
                        return (
                            <Link
                                key={item.key}
                                href={item.href}
                                className="group block min-w-0 transition-colors hover:bg-surface-muted/45"
                            >
                                {inner}
                            </Link>
                        );
                    }

                    return (
                        <div key={item.key} className="min-w-0">
                            {inner}
                        </div>
                    );
                })}
            </div>
        </section>
    );
}

export function KpiDelta({ value }: { value: number | null }) {
    if (value === null || value === undefined) {
        return <span className="text-xs text-text-muted">—</span>;
    }
    const up = value >= 0;
    const Icon = up ? ArrowUpRight : ArrowDownRight;
    return (
        <span
            className={`inline-flex items-center gap-0.5 rounded-md px-1.5 py-0.5 text-[11px] font-medium tabular-nums ${
                up
                    ? "bg-emerald-50 text-emerald-700"
                    : "bg-rose-50 text-rose-700"
            }`}
        >
            <Icon className="h-3 w-3" />
            {formatGrowth(value).replace("+", "")}
        </span>
    );
}

export type ActionStripItem = {
    href: string;
    label: string;
    value: number;
    unit: string;
    tone?: "default" | "danger";
};

/**
 * Strip tindakan cepat 1 baris: tenang saat 0, penanda titik halus saat perlu perhatian.
 */
export function DashboardActionStrip({
    items,
    ariaLabel = "Perlu tindakan",
}: {
    items: ActionStripItem[];
    ariaLabel?: string;
}) {
    return (
        <section
            aria-label={ariaLabel}
            className="overflow-hidden rounded-xl border border-border-subtle bg-surface shadow-[0_1px_2px_rgba(15,23,42,0.03)]"
        >
            <div className="grid grid-cols-2 divide-y divide-border-subtle sm:divide-x lg:grid-cols-4 lg:divide-y-0">
                {items.map((item) => {
                    const hasIssue = item.value > 0;
                    const isDanger = hasIssue && item.tone === "danger";
                    const dotCls = isDanger
                        ? "bg-rose-500"
                        : hasIssue
                          ? "bg-amber-500"
                          : "bg-emerald-500";
                    return (
                        <Link
                            key={item.label}
                            href={item.href}
                            className="group flex items-center justify-between gap-3 px-4 py-3 transition-colors hover:bg-surface-muted/50 sm:px-5"
                        >
                            <div className="min-w-0">
                                <p className="flex items-center gap-2 truncate text-[12px] font-medium text-text-muted">
                                    <span
                                        className={`h-1.5 w-1.5 shrink-0 rounded-full ${dotCls}`}
                                    />
                                    <span className="truncate">
                                        {item.label}
                                    </span>
                                </p>
                                <p className="mt-1 flex items-baseline gap-1.5 tabular-nums">
                                    <span
                                        className={`text-[15px] font-semibold ${
                                            isDanger
                                                ? "text-rose-700"
                                                : "text-text-primary"
                                        }`}
                                    >
                                        {item.value.toLocaleString("id-ID")}
                                    </span>
                                    <span className="text-[11.5px] text-text-muted">
                                        {item.unit}
                                    </span>
                                </p>
                            </div>
                            <ChevronRight className="h-4 w-4 shrink-0 text-text-muted/60 transition-transform group-hover:translate-x-0.5 group-hover:text-navy" />
                        </Link>
                    );
                })}
            </div>
        </section>
    );
}

export type WorkspaceTabItem<T extends string> = {
    key: T;
    label: string;
    badge?: string | number | null;
    statusDot?: "live" | "connected" | "idle";
};

/**
 * Navigasi ruang kerja Beranda: menjaga halaman utama tetap ringkas tanpa tumpukan kartu vertikal.
 */
export function DashboardWorkspaceTabs<T extends string>({
    tabs,
    value,
    onChange,
    rightSlot,
    ariaLabel = "Bagian Beranda",
}: {
    tabs: ReadonlyArray<WorkspaceTabItem<T>>;
    value: T;
    onChange: (next: T) => void;
    rightSlot?: ReactNode;
    ariaLabel?: string;
}) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border-subtle">
            <div
                role="tablist"
                aria-label={ariaLabel}
                className="no-scrollbar -mb-px flex min-w-0 items-center gap-5 overflow-x-auto"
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
                            className={`inline-flex h-10 shrink-0 items-center gap-2 border-b-2 text-[13px] whitespace-nowrap transition-colors ${
                                active
                                    ? "border-navy font-semibold text-navy"
                                    : "border-transparent font-medium text-text-muted hover:border-slate-300 hover:text-text-primary"
                            }`}
                        >
                            {tab.statusDot === "live" && (
                                <span className="h-1.5 w-1.5 rounded-full bg-rose-500" />
                            )}
                            {tab.statusDot === "connected" && (
                                <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" />
                            )}
                            <span>{tab.label}</span>
                            {tab.badge !== undefined &&
                                tab.badge !== null &&
                                tab.badge !== "" && (
                                    <span
                                        className={`rounded-md px-1.5 py-px text-[11px] font-medium tabular-nums ${
                                            active
                                                ? "bg-navy/[0.08] text-navy"
                                                : "bg-surface-muted text-text-muted"
                                        }`}
                                    >
                                        {tab.badge}
                                    </span>
                                )}
                        </button>
                    );
                })}
            </div>
            {rightSlot && (
                <div className="hidden shrink-0 pb-1 sm:block">{rightSlot}</div>
            )}
        </div>
    );
}
