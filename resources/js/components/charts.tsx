import { useEffect, useState } from 'react';
import {
    channelColorHex,
    formatGrowth,
    formatRupiah,
    formatRupiahCompact,
} from '@/lib/format';
import type { PeriodReportRow } from '@/types';

const CHANNEL_SERIES = [
    { key: 'web_junso' as const, label: 'Website junso.id', color: '#133A2E' },
    { key: 'shopee' as const, label: 'Shopee', color: '#C85A32' },
    { key: 'tiktok' as const, label: 'TikTok Shop', color: '#4B5550' },
];

export function SalesReportChart({
    rows,
    metric,
}: {
    rows: PeriodReportRow[];
    metric: 'gross' | 'net';
}) {
    const [selectedIdx, setSelectedIdx] = useState<number>(
        Math.max(0, rows.length - 1),
    );

    useEffect(() => {
        if (rows.length === 0) {
            setSelectedIdx(0);
            return;
        }
        const lastWithOrders = [...rows]
            .reverse()
            .findIndex((r) => r.orders_count > 0);
        if (lastWithOrders >= 0) {
            setSelectedIdx(rows.length - 1 - lastWithOrders);
        } else {
            setSelectedIdx(rows.length - 1);
        }
    }, [rows]);

    if (rows.length === 0) {
        return (
            <div className="flex h-56 items-center justify-center rounded-xl border border-dashed border-border-subtle bg-surface-muted/40 px-4 text-center text-xs text-text-muted">
                Belum ada transaksi lunas pada rentang periode ini. Pesanan
                berstatus batal atau belum dibayar tidak ditampilkan ke omzet.
            </div>
        );
    }

    // Jika baris terlalu banyak (misal 30 hari), tampilkan maksimal 16 bar terbaru di diagram agar tetap lega di layar HP & desktop;
    // seluruh baris tetap bisa dilihat di tabel rekap tepat di bawah diagram.
    const visibleRows = rows.length > 16 ? rows.slice(-16) : rows;
    const safeIdx = Math.min(selectedIdx, visibleRows.length - 1);
    const activeRow = visibleRows[Math.max(0, safeIdx)];

    const getRowValue = (r: PeriodReportRow): number =>
        metric === 'gross' ? r.gross_amount : r.net_payout;

    const getChannelValue = (
        r: PeriodReportRow,
        ch: 'web_junso' | 'shopee' | 'tiktok',
    ): number =>
        metric === 'gross' ? r.channels[ch].gross : r.channels[ch].net;

    const maxVal = Math.max(100_000, ...visibleRows.map(getRowValue));

    const width = 720;
    const height = 250;
    const padLeft = 72;
    const padRight = 18;
    const padTop = 26;
    const padBottom = 38;
    const plotW = width - padLeft - padRight;
    const plotH = height - padTop - padBottom;

    const ticks = [0, 0.33, 0.66, 1].map((ratio) => Math.round(maxVal * ratio));
    const slotW = plotW / visibleRows.length;
    const barW = Math.min(48, Math.max(14, slotW * 0.56));
    const showTopValues = visibleRows.length <= 12;

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-4 text-xs">
                    {CHANNEL_SERIES.map((ch) => (
                        <span
                            key={ch.key}
                            className="inline-flex items-center gap-1.5 font-medium text-text-primary"
                        >
                            <span
                                className="h-2.5 w-2.5 rounded-sm"
                                style={{ backgroundColor: ch.color }}
                            />
                            {ch.label}
                        </span>
                    ))}
                </div>
                {rows.length > visibleRows.length && (
                    <span className="text-[11px] text-text-muted">
                        Menampilkan {visibleRows.length} periode terakhir di
                        diagram (semua {rows.length} baris ada di tabel)
                    </span>
                )}
            </div>

            <div className="overflow-x-auto">
                <svg
                    viewBox={`0 0 ${width} ${height}`}
                    className="h-auto w-full min-w-[460px] select-none"
                    role="img"
                    aria-label="Diagram penjualan per periode"
                >
                    {ticks.map((val, idx) => {
                        const y = padTop + plotH - (val / maxVal) * plotH;
                        return (
                            <g key={idx}>
                                <line
                                    x1={padLeft}
                                    x2={width - padRight}
                                    y1={y}
                                    y2={y}
                                    stroke="#E6E3DC"
                                    strokeDasharray={idx === 0 ? undefined : '4 4'}
                                    strokeWidth="1"
                                />
                                <text
                                    x={padLeft - 8}
                                    y={y + 4}
                                    textAnchor="end"
                                    fontSize="10.5"
                                    fill="#626863"
                                    className="tabular-nums"
                                >
                                    {val === 0 ? 'Rp 0' : formatRupiahCompact(val)}
                                </text>
                            </g>
                        );
                    })}

                    {visibleRows.map((row, i) => {
                        const centerX = padLeft + slotW * i + slotW / 2;
                        const x = centerX - barW / 2;
                        const totalVal = getRowValue(row);
                        const isSelected = i === safeIdx;

                        let currentTopY = padTop + plotH;
                        const segments = CHANNEL_SERIES.map((ch) => {
                            const val = getChannelValue(row, ch.key);
                            const segH = val > 0 ? (val / maxVal) * plotH : 0;
                            const y = currentTopY - segH;
                            currentTopY = y;
                            return { ...ch, val, segH, y };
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
                                    rx="6"
                                    fill={
                                        isSelected
                                            ? 'rgba(19, 58, 46, 0.05)'
                                            : 'transparent'
                                    }
                                />

                                {segments.length === 0 ? (
                                    <rect
                                        x={x}
                                        y={padTop + plotH - 3}
                                        width={barW}
                                        height={3}
                                        rx="1.5"
                                        fill="#DEDAD0"
                                    />
                                ) : (
                                    segments.map((seg, sIdx) => (
                                        <rect
                                            key={seg.key}
                                            x={x}
                                            y={seg.y}
                                            width={barW}
                                            height={Math.max(2, seg.segH)}
                                            rx={
                                                sIdx === segments.length - 1
                                                    ? 4
                                                    : 0
                                            }
                                            fill={seg.color}
                                            opacity={isSelected ? 1 : 0.85}
                                        />
                                    ))
                                )}

                                {showTopValues && totalVal > 0 && (
                                    <text
                                        x={centerX}
                                        y={Math.max(12, currentTopY - 6)}
                                        textAnchor="middle"
                                        fontSize="10"
                                        fontWeight="600"
                                        fill="#171C19"
                                        className="tabular-nums"
                                    >
                                        {formatRupiahCompact(totalVal)}
                                    </text>
                                )}

                                <text
                                    x={centerX}
                                    y={height - 14}
                                    textAnchor="middle"
                                    fontSize="10.5"
                                    fontWeight={isSelected ? '700' : '500'}
                                    fill={isSelected ? '#133A2E' : '#626863'}
                                >
                                    {row.short_label}
                                </text>
                            </g>
                        );
                    })}
                </svg>
            </div>

            {activeRow && (
                <div className="grid gap-3 rounded-xl border border-border-subtle bg-surface-muted/60 p-3.5 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <p className="text-[11px] font-medium text-text-muted">
                            Periode Dipilih
                        </p>
                        <p className="mt-0.5 text-sm font-bold text-text-primary">
                            {activeRow.label}
                        </p>
                        <p className="tabular-nums text-[11px] text-text-muted">
                            {activeRow.orders_count} order ·{' '}
                            {activeRow.units_sold} pcs terjual
                            {activeRow.growth_pct !== null && (
                                <span
                                    className={`ml-1.5 font-semibold ${
                                        activeRow.growth_pct >= 0
                                            ? 'text-success'
                                            : 'text-danger'
                                    }`}
                                >
                                    ({formatGrowth(activeRow.growth_pct)})
                                </span>
                            )}
                        </p>
                    </div>

                    <div>
                        <p className="text-[11px] font-medium text-text-muted">
                            Omzet & Net Payout
                        </p>
                        <p className="tabular-nums mt-0.5 text-sm font-bold text-navy">
                            {formatRupiah(activeRow.gross_amount)}
                        </p>
                        <p className="tabular-nums text-[11px] text-text-muted">
                            Net {formatRupiah(activeRow.net_payout)} · AOV{' '}
                            {formatRupiahCompact(activeRow.avg_order_value)}
                        </p>
                    </div>

                    <div className="sm:col-span-2 lg:col-span-2">
                        <p className="text-[11px] font-medium text-text-muted">
                            Rincian Per Kanal
                        </p>
                        <div className="mt-1 grid grid-cols-3 gap-2">
                            {CHANNEL_SERIES.map((ch) => (
                                <div
                                    key={ch.key}
                                    className="rounded-lg bg-surface px-2.5 py-1.5 shadow-[0_1px_1px_rgba(0,0,0,0.03)]"
                                >
                                    <p className="flex items-center gap-1 text-[10px] font-medium text-text-muted">
                                        <span
                                            className="h-2 w-2 rounded-full"
                                            style={{ backgroundColor: ch.color }}
                                        />
                                        {ch.key === 'web_junso'
                                            ? 'Website'
                                            : ch.key === 'shopee'
                                              ? 'Shopee'
                                              : 'TikTok'}
                                    </p>
                                    <p className="tabular-nums text-xs font-semibold text-text-primary">
                                        {formatRupiahCompact(
                                            activeRow.channels[ch.key].gross,
                                        )}
                                    </p>
                                    <p className="tabular-nums text-[10px] text-text-muted">
                                        {activeRow.channels[ch.key].orders} order
                                    </p>
                                </div>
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
    const total = channels.reduce((acc, c) => acc + c.gross_amount, 0);
    const radius = 52;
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

    return (
        <div className="flex flex-col items-center gap-5 sm:flex-row">
            <div className="relative h-36 w-36 shrink-0">
                <svg viewBox="0 0 140 140" className="h-full w-full -rotate-90">
                    <circle
                        cx="70"
                        cy="70"
                        r={radius}
                        fill="none"
                        stroke="#ECE9E0"
                        strokeWidth="18"
                    />
                    {total > 0 &&
                        slices.map(
                            (slice) =>
                                slice.dash > 0 && (
                                    <circle
                                        key={slice.id}
                                        cx="70"
                                        cy="70"
                                        r={radius}
                                        fill="none"
                                        stroke={slice.color}
                                        strokeWidth="18"
                                        strokeDasharray={`${slice.dash} ${circumference}`}
                                        strokeDashoffset={slice.offset}
                                    />
                                ),
                        )}
                </svg>
                <div className="absolute inset-0 flex flex-col items-center justify-center text-center">
                    <span className="text-[10px] font-medium text-text-muted">
                        Total Omzet
                    </span>
                    <span className="tabular-nums text-xs font-bold text-text-primary">
                        {formatRupiahCompact(total)}
                    </span>
                </div>
            </div>

            <div className="w-full min-w-0 flex-1 space-y-2.5">
                {slices.map((s) => (
                    <div key={s.id} className="space-y-1">
                        <div className="flex items-center justify-between gap-2 text-xs">
                            <span className="flex min-w-0 items-center gap-2 font-medium text-text-primary">
                                <span
                                    className="h-2.5 w-2.5 shrink-0 rounded-sm"
                                    style={{ backgroundColor: s.color }}
                                />
                                <span className="truncate">{s.name}</span>
                            </span>
                            <span className="tabular-nums shrink-0 font-semibold text-text-primary">
                                {s.pct}% · {formatRupiah(s.gross_amount)}
                            </span>
                        </div>
                        <div className="h-1.5 w-full overflow-hidden rounded-full bg-surface-muted">
                            <div
                                className="h-full rounded-full transition-all"
                                style={{
                                    width: `${s.gross_amount > 0 ? Math.max(4, s.pct) : 0}%`,
                                    backgroundColor: s.color,
                                }}
                            />
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}
