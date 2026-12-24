import { useEffect, useId, useState } from "react";
import {
    channelColorHex,
    formatGrowth,
    formatRupiah,
    formatRupiahCompact,
} from "@/lib/format";
import type { PeriodReportRow } from "@/types";

const CHANNEL_SERIES = [
    { key: "web_junso" as const, label: "Website junso.id", color: channelColorHex("web_junso") },
    { key: "shopee" as const, label: "Shopee", color: channelColorHex("shopee") },
    { key: "tiktok" as const, label: "TikTok Shop", color: channelColorHex("tiktok") },
    { key: "offline_event" as const, label: "Event Offline", color: channelColorHex("offline_event") },
];

function niceMax(raw: number, minFloor = 100_000): number {
    const val = Math.max(minFloor, raw);
    const pow = Math.pow(10, Math.floor(Math.log10(val)));
    const norm = val / pow;
    const nice =
        norm <= 1
            ? 1
            : norm <= 1.25
              ? 1.25
              : norm <= 1.5
                ? 1.5
                : norm <= 2
                  ? 2
                  : norm <= 2.5
                    ? 2.5
                    : norm <= 5
                      ? 5
                      : 10;
    return Math.ceil(nice * pow);
}

function buildSmoothPath(pts: Array<{ x: number; y: number }>): string {
    if (pts.length === 0) return "";
    if (pts.length === 1)
        return `M ${pts[0].x.toFixed(1)} ${pts[0].y.toFixed(1)}`;
    let d = `M ${pts[0].x.toFixed(1)} ${pts[0].y.toFixed(1)}`;
    for (let i = 0; i < pts.length - 1; i++) {
        const p0 = pts[Math.max(0, i - 1)];
        const p1 = pts[i];
        const p2 = pts[i + 1];
        const p3 = pts[Math.min(pts.length - 1, i + 2)];
        const cp1x = p1.x + (p2.x - p0.x) / 6;
        const cp1y = p1.y + (p2.y - p0.y) / 6;
        const cp2x = p2.x - (p3.x - p1.x) / 6;
        const cp2y = p2.y - (p3.y - p1.y) / 6;
        // Clamp control Y to avoid overshoot below baseline
        const minY = Math.min(p1.y, p2.y);
        const maxY = Math.max(p1.y, p2.y);
        const c1y = Math.max(minY, Math.min(maxY, cp1y));
        const c2y = Math.max(minY, Math.min(maxY, cp2y));
        d += ` C ${cp1x.toFixed(1)} ${c1y.toFixed(1)}, ${cp2x.toFixed(1)} ${c2y.toFixed(1)}, ${p2.x.toFixed(1)} ${p2.y.toFixed(1)}`;
    }
    return d;
}

export function MiniSparkline({
    values,
    color,
    variant = "line",
}: {
    values: number[];
    color: string;
    variant?: "line" | "bars" | "area";
}) {
    const gradId = useId().replace(/:/g, "");
    const pts =
        values.length >= 2 ? values : [0, ...(values.length ? values : [1, 2])];
    const max = Math.max(1, ...pts);
    const min = Math.min(0, ...pts);
    const span = Math.max(1, max - min);

    if (variant === "bars") {
        const bars =
            pts.length < 8
                ? [...Array(8 - pts.length).fill(0), ...pts]
                : pts.slice(-12);
        const w = 140;
        const h = 44;
        const gap = w / bars.length;
        return (
            <svg
                viewBox={`0 0 ${w} ${h}`}
                className="h-11 w-full"
                aria-hidden="true"
            >
                {bars.map((val, idx) => {
                    const barH = Math.max(
                        4,
                        Math.round(((val - min) / span) * (h - 6)),
                    );
                    return (
                        <rect
                            key={idx}
                            x={idx * gap + 2}
                            y={h - barH}
                            width={Math.max(4, gap - 5)}
                            height={barH}
                            rx="2"
                            fill={color}
                            opacity={val > 0 ? 0.88 : 0.25}
                        />
                    );
                })}
            </svg>
        );
    }

    const w = 160;
    const h = 44;
    const coords = pts.map((val, idx) => {
        const x = (idx / Math.max(1, pts.length - 1)) * w;
        const y = h - 5 - ((val - min) / span) * (h - 12);
        return { x, y };
    });

    const linePath = coords
        .map(
            (c, idx) =>
                `${idx === 0 ? "M" : "L"} ${c.x.toFixed(1)} ${c.y.toFixed(1)}`,
        )
        .join(" ");
    const areaPath = `${linePath} L ${w} ${h} L 0 ${h} Z`;

    return (
        <svg
            viewBox={`0 0 ${w} ${h}`}
            className="h-11 w-full overflow-visible"
            aria-hidden="true"
        >
            <defs>
                <linearGradient
                    id={`spark-${gradId}`}
                    x1="0"
                    y1="0"
                    x2="0"
                    y2="1"
                >
                    <stop
                        offset="0%"
                        stopColor={color}
                        stopOpacity={variant === "area" ? 0.28 : 0.14}
                    />
                    <stop offset="100%" stopColor={color} stopOpacity="0" />
                </linearGradient>
            </defs>
            <path d={areaPath} fill={`url(#spark-${gradId})`} />
            <path
                d={linePath}
                fill="none"
                stroke={color}
                strokeWidth="2"
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </svg>
    );
}

export function DualTrendAreaChart({
    rows,
    chartType = "line",
}: {
    rows: PeriodReportRow[];
    chartType?: "line" | "bar";
}) {
    const gradId = useId().replace(/:/g, "");
    const [selectedIdx, setSelectedIdx] = useState<number>(
        Math.max(0, rows.length - 1),
    );

    useEffect(() => {
        if (rows.length === 0) {
            setSelectedIdx(0);
            return;
        }
        const revIdx = [...rows].reverse().findIndex((r) => r.orders_count > 0);
        setSelectedIdx(
            revIdx >= 0 ? rows.length - 1 - revIdx : rows.length - 1,
        );
    }, [rows]);

    if (rows.length === 0) {
        return (
            <div className="flex h-36 items-center justify-center rounded-lg border border-dashed border-border-subtle bg-surface-muted/40 px-4 text-center text-[13px] text-text-muted">
                Belum ada pesanan terbayar pada rentang periode ini. Order
                berstatus batal atau belum dibayar tidak masuk ke grafik omzet.
            </div>
        );
    }

    const visibleRows = rows.length > 14 ? rows.slice(-14) : rows;
    const safeIdx = Math.min(selectedIdx, visibleRows.length - 1);
    const activeRow = visibleRows[Math.max(0, safeIdx)];

    const rawMax = Math.max(
        100_000,
        ...visibleRows.map((r) => Math.max(r.gross_amount, r.net_payout)),
    );
    const maxVal = niceMax(rawMax, 100_000);

    const width = 680;
    const height = 256;
    const padLeft = 72;
    const padRight = 24;
    const padTop = 38;
    const padBottom = 34;
    const plotW = width - padLeft - padRight;
    const plotH = height - padTop - padBottom;
    const ticks = [0, 0.25, 0.5, 0.75, 1].map((ratio) =>
        Math.round(maxVal * ratio),
    );

    const getX = (idx: number): number => {
        if (visibleRows.length === 1) {
            return padLeft + plotW / 2;
        }
        if (chartType === "bar") {
            const slotW = plotW / visibleRows.length;
            return padLeft + slotW * idx + slotW / 2;
        }
        return padLeft + (idx / (visibleRows.length - 1)) * plotW;
    };

    const getY = (val: number): number =>
        padTop + plotH - (val / maxVal) * plotH;

    const grossPoints = visibleRows.map((r, i) => ({
        x: getX(i),
        y: getY(r.gross_amount),
    }));
    const netPoints = visibleRows.map((r, i) => ({
        x: getX(i),
        y: getY(r.net_payout),
    }));

    const grossPath = buildSmoothPath(grossPoints);
    const netPath = buildSmoothPath(netPoints);

    const grossAreaPath =
        visibleRows.length === 1
            ? ""
            : `${grossPath} L ${grossPoints[grossPoints.length - 1].x.toFixed(1)} ${(padTop + plotH).toFixed(1)} L ${grossPoints[0].x.toFixed(1)} ${(padTop + plotH).toFixed(1)} Z`;

    const slotW = plotW / visibleRows.length;
    const barW = Math.min(44, Math.max(14, slotW * 0.54));

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                {chartType === "line" ? (
                    <div className="flex flex-wrap items-center gap-x-5 gap-y-1.5">
                        <span className="inline-flex items-center gap-2 text-[13px] font-medium text-text-primary">
                            <span className="h-2 w-2 rounded-full bg-navy" />
                            Penjualan Kotor
                        </span>
                        <span className="inline-flex items-center gap-2 text-[13px] font-medium text-text-secondary">
                            <span className="h-2 w-2 rounded-full bg-[#7180B6]" />
                            Uang Bersih
                        </span>
                    </div>
                ) : (
                    <div className="flex flex-wrap items-center gap-3.5">
                        {CHANNEL_SERIES.map((ch) => (
                            <span
                                key={ch.key}
                                className="inline-flex items-center gap-1.5 font-semibold text-text-primary"
                            >
                                <span
                                    className="h-2.5 w-2.5 rounded-full"
                                    style={{ backgroundColor: ch.color }}
                                />
                                {ch.label}
                            </span>
                        ))}
                    </div>
                )}

                {rows.length > visibleRows.length && (
                    <span className="text-[11px] text-text-muted">
                        Menampilkan {visibleRows.length} periode terbaru
                    </span>
                )}
            </div>

            <div
                role="region"
                aria-label="Diagram tren omzet penjualan"
                tabIndex={0}
                className="w-full max-w-full overflow-x-auto focus-visible:outline-none"
            >
                <svg
                    viewBox={`0 0 ${width} ${height}`}
                    className={
                        visibleRows.length <= 6
                            ? "h-auto w-full min-w-[280px] select-none"
                            : "h-auto w-full min-w-[440px] select-none"
                    }
                    role="img"
                    aria-label="Diagram tren omzet penjualan"
                >
                    <defs>
                        <linearGradient
                            id={`area-${gradId}`}
                            x1="0"
                            y1="0"
                            x2="0"
                            y2="1"
                        >
                            <stop
                                offset="0%"
                                stopColor="#09103A"
                                stopOpacity="0.10"
                            />
                            <stop
                                offset="100%"
                                stopColor="#09103A"
                                stopOpacity="0.00"
                            />
                        </linearGradient>
                    </defs>

                    {ticks.map((val, idx) => {
                        const y = getY(val);
                        return (
                            <g key={idx}>
                                <line
                                    x1={padLeft}
                                    x2={width - padRight}
                                    y1={y}
                                    y2={y}
                                    stroke="#E3E7EF"
                                    strokeDasharray={
                                        idx === 0 ? undefined : "3 4"
                                    }
                                    strokeWidth="1"
                                />
                                <text
                                    x={padLeft - 10}
                                    y={y + 4}
                                    textAnchor="end"
                                    fontSize="11"
                                    fill="#526075"
                                    className="tabular-nums"
                                >
                                    {val === 0
                                        ? "Rp 0"
                                        : formatRupiahCompact(val)}
                                </text>
                            </g>
                        );
                    })}

                    {chartType === "line" ? (
                        <>
                            {grossAreaPath && (
                                <path
                                    d={grossAreaPath}
                                    fill={`url(#area-${gradId})`}
                                />
                            )}
                            {visibleRows.length > 1 && (
                                <>
                                    <path
                                        d={grossPath}
                                        fill="none"
                                        stroke="#09103A"
                                        strokeWidth="2"
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                    />
                                    <path
                                        d={netPath}
                                        fill="none"
                                        stroke="#7180B6"
                                        strokeWidth="1.75"
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                    />
                                </>
                            )}

                            {visibleRows.map((row, i) => {
                                const cx = getX(i);
                                const cyGross = getY(row.gross_amount);
                                const cyNet = getY(row.net_payout);
                                const isSelected = i === safeIdx;

                                return (
                                    <g
                                        key={row.key}
                                        className="cursor-pointer"
                                        onMouseEnter={() => setSelectedIdx(i)}
                                        onClick={() => setSelectedIdx(i)}
                                    >
                                        <rect
                                            x={cx - Math.max(18, slotW / 2)}
                                            y={padTop}
                                            width={Math.max(36, slotW)}
                                            height={plotH}
                                            fill="transparent"
                                        />
                                        {isSelected && (
                                            <line
                                                x1={cx}
                                                x2={cx}
                                                y1={padTop}
                                                y2={padTop + plotH}
                                                stroke="#94A3B8"
                                                strokeDasharray="3 3"
                                                strokeWidth="1"
                                            />
                                        )}
                                        <circle
                                            cx={cx}
                                            cy={cyNet}
                                            r={isSelected ? 4.5 : 3}
                                            fill="#FFFFFF"
                                            stroke="#7180B6"
                                            strokeWidth="1.75"
                                        />
                                        <circle
                                            cx={cx}
                                            cy={cyGross}
                                            r={isSelected ? 5 : 3.5}
                                            fill={
                                                isSelected
                                                    ? "#09103A"
                                                    : "#FFFFFF"
                                            }
                                            stroke={
                                                isSelected
                                                    ? "#FFFFFF"
                                                    : "#09103A"
                                            }
                                            strokeWidth="2"
                                        />
                                        {isSelected && (
                                            <g>
                                                <rect
                                                    x={Math.min(
                                                        width - padRight - 96,
                                                        Math.max(
                                                            padLeft,
                                                            cx - 48,
                                                        ),
                                                    )}
                                                    y={Math.max(
                                                        4,
                                                        cyGross - 30,
                                                    )}
                                                    width="96"
                                                    height="22"
                                                    rx="6"
                                                    fill="#09103A"
                                                />
                                                <text
                                                    x={Math.min(
                                                        width - padRight - 48,
                                                        Math.max(
                                                            padLeft + 48,
                                                            cx,
                                                        ),
                                                    )}
                                                    y={Math.max(
                                                        18,
                                                        cyGross - 15.5,
                                                    )}
                                                    textAnchor="middle"
                                                    fontSize="10.5"
                                                    fontWeight="700"
                                                    fill="#FFFFFF"
                                                    className="tabular-nums"
                                                >
                                                    {formatRupiahCompact(
                                                        row.gross_amount,
                                                    )}
                                                </text>
                                            </g>
                                        )}
                                        <text
                                            x={cx}
                                            y={height - 10}
                                            textAnchor="middle"
                                            fontSize="10.5"
                                            fontWeight={
                                                isSelected ? "700" : "500"
                                            }
                                            fill={
                                                isSelected
                                                    ? "#09103A"
                                                    : "#64748B"
                                            }
                                        >
                                            {row.short_label}
                                        </text>
                                    </g>
                                );
                            })}
                        </>
                    ) : (
                        visibleRows.map((row, i) => {
                            const cx = getX(i);
                            const x = cx - barW / 2;
                            const isSelected = i === safeIdx;
                            let currentTopY = padTop + plotH;

                            const segments = CHANNEL_SERIES.map((ch) => {
                                const val = row.channels[ch.key]?.gross ?? 0;
                                const segH =
                                    val > 0 ? (val / maxVal) * plotH : 0;
                                const y = currentTopY - segH;
                                currentTopY = y;
                                return { ...ch, segH, y };
                            }).filter((s) => s.segH > 0);

                            return (
                                <g
                                    key={row.key}
                                    className="cursor-pointer"
                                    onMouseEnter={() => setSelectedIdx(i)}
                                    onClick={() => setSelectedIdx(i)}
                                >
                                    <rect
                                        x={padLeft + slotW * i + 2}
                                        y={padTop}
                                        width={Math.max(10, slotW - 4)}
                                        height={plotH}
                                        rx="8"
                                        fill={
                                            isSelected
                                                ? "rgba(9, 16, 58, 0.06)"
                                                : "transparent"
                                        }
                                    />
                                    {segments.length === 0 ? (
                                        <rect
                                            x={x}
                                            y={padTop + plotH - 3}
                                            width={barW}
                                            height={3}
                                            rx="1.5"
                                            fill="#E2E5F0"
                                        />
                                    ) : (
                                        segments.map((seg, sIdx) => (
                                            <rect
                                                key={seg.key}
                                                x={x}
                                                y={seg.y}
                                                width={barW}
                                                height={Math.max(3, seg.segH)}
                                                rx={
                                                    sIdx === segments.length - 1
                                                        ? 5
                                                        : 0
                                                }
                                                fill={seg.color}
                                                opacity={isSelected ? 1 : 0.88}
                                            />
                                        ))
                                    )}
                                    {isSelected && row.gross_amount > 0 && (
                                        <text
                                            x={cx}
                                            y={Math.max(16, currentTopY - 8)}
                                            textAnchor="middle"
                                            fontSize="10.5"
                                            fontWeight="700"
                                            fill="#09103A"
                                            className="tabular-nums"
                                        >
                                            {formatRupiahCompact(
                                                row.gross_amount,
                                            )}
                                        </text>
                                    )}
                                    <text
                                        x={cx}
                                        y={height - 10}
                                        textAnchor="middle"
                                        fontSize="10.5"
                                        fontWeight={isSelected ? "700" : "500"}
                                        fill={
                                            isSelected ? "#09103A" : "#64748B"
                                        }
                                    >
                                        {row.short_label}
                                    </text>
                                </g>
                            );
                        })
                    )}
                </svg>
            </div>

            {activeRow && (
                <div className="grid grid-cols-1 gap-4 border-t border-border-subtle pt-4 sm:grid-cols-3">
                    <div>
                        <p className="text-xs text-text-muted">
                            Periode dipilih
                        </p>
                        <p className="mt-0.5 text-[13px] font-semibold text-text-primary">
                            {activeRow.label}
                        </p>
                        <p className="tabular-nums text-xs text-text-muted">
                            {activeRow.orders_count} pesanan ·{" "}
                            {activeRow.units_sold} unit
                            {activeRow.growth_pct !== null && (
                                <span
                                    className={`ml-1.5 font-medium ${
                                        activeRow.growth_pct >= 0
                                            ? "text-success"
                                            : "text-danger"
                                    }`}
                                >
                                    {formatGrowth(activeRow.growth_pct)}
                                </span>
                            )}
                        </p>
                    </div>

                    <div>
                        <p className="text-xs text-text-muted">
                            Penjualan kotor
                        </p>
                        <p className="tabular-nums mt-0.5 text-[13px] font-semibold text-text-primary">
                            {formatRupiah(activeRow.gross_amount)}
                        </p>
                        <p className="tabular-nums text-xs text-text-muted">
                            Bersih {formatRupiahCompact(activeRow.net_payout)} ·
                            rata-rata{" "}
                            {formatRupiahCompact(activeRow.avg_order_value)}
                        </p>
                    </div>

                    <div>
                        <p className="text-xs text-text-muted">Per toko</p>
                        <div className="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-xs tabular-nums">
                            {CHANNEL_SERIES.map((ch) => (
                                <span
                                    key={ch.key}
                                    className="inline-flex items-center gap-1 font-medium text-text-primary"
                                >
                                    <span
                                        className="h-2 w-2 rounded-full"
                                        style={{ backgroundColor: ch.color }}
                                    />
                                    {ch.key === "web_junso"
                                        ? "Web"
                                        : ch.key === "shopee"
                                          ? "Shopee"
                                          : ch.key === "tiktok"
                                            ? "TikTok"
                                            : "Offline"}
                                    :{" "}
                                    {formatRupiahCompact(
                                        activeRow.channels[ch.key]?.gross ?? 0,
                                    )}
                                </span>
                            ))}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

export function ChannelShareDonut({
    channels,
}: {
    channels: Array<{
        id: number;
        code: string;
        name: string;
        gross_amount: number;
        orders_count: number;
        units_sold: number;
    }>;
}) {
    const [hoveredId, setHoveredId] = useState<number | null>(null);
    const total = channels.reduce((acc, c) => acc + c.gross_amount, 0);
    const sorted = [...channels].sort(
        (a, b) => b.gross_amount - a.gross_amount,
    );
    const topPct =
        total > 0 && sorted[0]
            ? Math.round((sorted[0].gross_amount / total) * 100)
            : 0;

    const radius = 44;
    const circumference = 2 * Math.PI * radius;

    let cumulative = 0;
    const slices = channels.map((ch) => {
        const pct = total > 0 ? ch.gross_amount / total : 0;
        const dash = pct * circumference;
        const offset = -cumulative * circumference;
        cumulative += pct;
        return {
            ...ch,
            pct: Math.round(pct * 100),
            dash,
            offset,
            color: channelColorHex(ch.code),
        };
    });

    const activeSlice =
        hoveredId !== null ? slices.find((s) => s.id === hoveredId) : null;

    return (
        <div className="flex flex-col items-center gap-4 sm:flex-row sm:justify-between">
            <div className="w-full min-w-0 flex-1 space-y-2">
                {slices.map((s) => (
                    <button
                        key={s.id}
                        type="button"
                        onMouseEnter={() => setHoveredId(s.id)}
                        onMouseLeave={() => setHoveredId(null)}
                        onClick={() =>
                            setHoveredId((prev) => (prev === s.id ? null : s.id))
                        }
                        aria-pressed={hoveredId === s.id}
                        className={`flex min-h-[40px] w-full cursor-pointer items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-left text-[13px] transition-colors sm:min-h-0 sm:py-1 sm:text-xs ${
                            hoveredId === s.id ? "bg-surface-muted" : ""
                        }`}
                    >
                        <span className="flex min-w-0 items-center gap-2">
                            <span
                                className="h-2.5 w-2.5 shrink-0 rounded-full"
                                style={{ backgroundColor: s.color }}
                            />
                            <span className="truncate font-medium text-text-muted">
                                {s.name === "Website junso.id"
                                    ? "Website"
                                    : s.name}
                            </span>
                        </span>
                        <span className="shrink-0 tabular-nums font-semibold text-text-primary">
                            {formatRupiahCompact(s.gross_amount)}
                            <span className="ml-1 text-[11px] font-medium text-text-muted sm:text-[10.5px]">
                                ({s.pct}%)
                            </span>
                        </span>
                    </button>
                ))}
            </div>

            <div className="relative h-28 w-28 shrink-0">
                <svg viewBox="0 0 120 120" className="h-full w-full -rotate-90">
                    <circle
                        cx="60"
                        cy="60"
                        r={radius}
                        fill="none"
                        stroke="#EBEDF5"
                        strokeWidth="15"
                    />
                    {total > 0 &&
                        slices.map(
                            (slice) =>
                                slice.dash > 0 && (
                                    <circle
                                        key={slice.id}
                                        cx="60"
                                        cy="60"
                                        r={radius}
                                        fill="none"
                                        stroke={slice.color}
                                        strokeWidth={
                                            hoveredId === slice.id ? "18" : "15"
                                        }
                                        strokeDasharray={`${slice.dash} ${circumference}`}
                                        strokeDashoffset={slice.offset}
                                        className="cursor-pointer transition-all duration-200"
                                        onMouseEnter={() =>
                                            setHoveredId(slice.id)
                                        }
                                        onMouseLeave={() => setHoveredId(null)}
                                        onClick={() =>
                                            setHoveredId((prev) =>
                                                prev === slice.id
                                                    ? null
                                                    : slice.id,
                                            )
                                        }
                                    />
                                ),
                        )}
                </svg>
                <div className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                    <span className="tabular-nums text-sm font-bold text-text-primary">
                        {activeSlice ? `${activeSlice.pct}%` : `${topPct}%`}
                    </span>
                    <span className="max-w-[66px] truncate text-[10px] font-medium text-text-muted">
                        {activeSlice
                            ? activeSlice.name === "Website junso.id"
                                ? "Website"
                                : activeSlice.name
                            : "Dominan"}
                    </span>
                </div>
            </div>
        </div>
    );
}
