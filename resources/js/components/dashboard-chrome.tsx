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
 * Strip 4 KPI utama pada satu permukaan putih rata dengan divider hairline tipis.
 * Mobile: grid 2x2 dengan pembatas presisi; Desktop: 4 kolom rata.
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
                return "text-success";
            case "warning":
                return "text-amber-700";
            case "danger":
                return "text-danger";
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
            className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface"
        >
            <div className={`junso-kpi-grid grid gap-px bg-border-subtle ${colsClass}`}>
                {items.map((item) => {
                    const inner = (
                        <div className="flex h-full min-w-0 flex-col justify-between bg-surface px-3.5 py-3.5 transition-colors duration-150 group-hover:bg-surface-muted/50 sm:px-5 sm:py-4 lg:px-6 lg:py-5">
                            <div className="flex items-start justify-between gap-2">
                                <p className="line-clamp-2 text-[13px] leading-snug font-medium text-text-muted sm:truncate sm:text-[13px]">
                                    {item.label}
                                </p>
                                {item.href && (
                                    <ChevronRight className="mt-0.5 h-4 w-4 shrink-0 text-text-muted/60 transition-colors duration-150 group-hover:text-navy" />
                                )}
                            </div>
                            <div className="mt-1 flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                <p
                                    className={`break-words text-[17px] leading-[1.2] font-semibold tracking-[-0.025em] tabular-nums min-[400px]:text-[20px] sm:text-[26px] xl:text-[28px] ${valueTone(item.tone)}`}
                                >
                                    {item.value}
                                </p>
                                {item.growth !== null &&
                                    item.growth !== undefined && (
                                        <KpiDelta value={item.growth} />
                                    )}
                            </div>
                            {item.hint && (
                                <p className="mt-1.5 line-clamp-2 text-[12px] leading-snug text-text-muted tabular-nums sm:truncate">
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
                                className="group block min-w-0 bg-surface"
                            >
                                {inner}
                            </Link>
                        );
                    }

                    return (
                        <div key={item.key} className="min-w-0 bg-surface">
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
        return <span className="text-[12px] text-text-muted">—</span>;
    }
    const up = value >= 0;
    const Icon = up ? ArrowUpRight : ArrowDownRight;
    return (
        <span
            className={`inline-flex items-center gap-0.5 rounded px-1.5 py-0.5 text-[12px] font-medium tabular-nums ${
                up
                    ? "bg-emerald-50 text-success"
                    : "bg-rose-50 text-[#E11D48]"
            }`}
        >
            <Icon className="h-3.5 w-3.5" />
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
 * Strip tindakan cepat 1 baris: rata, tenang saat 0, titik status halus saat perlu tindakan.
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
            className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface"
        >
            <div className="junso-kpi-grid grid grid-cols-2 gap-px bg-border-subtle lg:grid-cols-4">
                {items.map((item) => {
                    const hasIssue = item.value > 0;
                    const isDanger = hasIssue && item.tone === "danger";
                    const dotCls = isDanger
                        ? "bg-danger"
                        : hasIssue
                          ? "bg-amber-500"
                          : "bg-success";
                    return (
                        <Link
                            key={item.label}
                            href={item.href}
                            className="group flex items-center justify-between gap-3 bg-surface px-4 py-3 transition-colors duration-150 hover:bg-surface-muted/60 sm:px-5 sm:py-3.5"
                        >
                            <div className="min-w-0">
                                <p className="flex items-center gap-2 truncate text-[12.5px] font-medium text-text-muted">
                                    <span
                                        className={`h-1.5 w-1.5 shrink-0 rounded-full ${dotCls}`}
                                    />
                                    <span className="truncate">
                                        {item.label}
                                    </span>
                                </p>
                                <p className="mt-1 flex items-baseline gap-1.5 tabular-nums">
                                    <span
                                        className={`text-[16px] font-semibold ${
                                            isDanger
                                                ? "text-danger"
                                                : "text-text-primary"
                                        }`}
                                    >
                                        {item.value.toLocaleString("id-ID")}
                                    </span>
                                    <span className="text-[12px] text-text-muted">
                                        {item.unit}
                                    </span>
                                </p>
                            </div>
                            <ChevronRight className="h-4 w-4 shrink-0 text-text-muted/60 transition-colors duration-150 group-hover:text-navy" />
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
 * Navigasi ruang kerja Beranda: garis bawah minimalis dengan active indicator navy.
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
                className="no-scrollbar -mb-px flex min-w-0 items-center gap-6 overflow-x-auto"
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
                            className={`inline-flex min-h-[48px] shrink-0 items-center gap-2 border-b-2 text-[14.5px] whitespace-nowrap transition-colors duration-150 sm:min-h-0 sm:h-10 sm:text-[14px] ${
                                active
                                    ? "border-navy font-semibold text-navy"
                                    : "border-transparent font-medium text-text-muted hover:border-border-subtle hover:text-text-primary"
                            }`}
                        >
                            {tab.statusDot === "live" && (
                                <span className="h-1.5 w-1.5 rounded-full bg-accent" />
                            )}
                            <span>{tab.label}</span>
                            {tab.badge !== undefined &&
                                tab.badge !== null &&
                                tab.badge !== "" && (
                                    <span
                                        className={`rounded px-1.5 py-px text-[12px] font-medium tabular-nums ${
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
                <div className="hidden shrink-0 pb-1.5 sm:block">
                    {rightSlot}
                </div>
            )}
        </div>
    );
}
