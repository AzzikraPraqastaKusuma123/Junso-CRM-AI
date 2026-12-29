import {
    AlertTriangle,
    BarChart3,
    CheckCircle2,
    Info,
    Package,
    Sparkles,
    Target,
    TrendingUp,
    Video,
    Wallet,
} from "lucide-react";
import { Fragment, useMemo, useState } from "react";
import { formatRupiah, formatRupiahCompact } from "@/lib/format";

export type Tone =
    "danger" | "warning" | "positive" | "info" | null | undefined;

export type FileBlock = {
    type: "file";
    id: string;
    name: string;
    mime: string | null;
    size: number;
    url: string;
    kind: "upload" | "generated";
};

export type ActionStatus =
    "pending" | "approved" | "cancelled" | "failed" | "expired";

export type ActionBlock = {
    type: "action";
    id: string;
    kind:
        | "send_note"
        | "review_task"
        | "report_admin"
        | "request_access"
        | "create_restock_po"
        | "push_marketplace_stock"
        | "save_business_targets"
        | "web_accept_payment"
        | "wa_group_reply"
        | "wa_group_announcement";
    title: string;
    fields: Array<{ label: string; value: string }>;
    files: Array<{ id: string; name: string }>;
    approve_label: string;
    status: ActionStatus;
    result: { message?: string; link?: string | null } | null;
};

export type Block =
    | {
          type: "stats";
          title?: string;
          items: Array<{
              label: string;
              value: string;
              hint?: string | null;
              tone?: Tone;
          }>;
      }
    | {
          type: "bar";
          title?: string;
          unit?: string;
          items: Array<{
              label: string;
              value: number;
              color?: string | null;
              tone?: Tone;
          }>;
      }
    | {
          type: "line";
          title?: string;
          unit?: string;
          points: Array<{ label: string; value: number }>;
      }
    | {
          type: "funnel";
          title?: string;
          steps: Array<{ label: string; value: number; unit?: string }>;
      }
    | {
          type: "table";
          title?: string;
          columns: string[];
          rows: string[][];
      }
    | {
          type: "list";
          title?: string;
          items: Array<{ text: string; tone?: Tone }>;
      }
    | FileBlock
    | ActionBlock;

export type Briefing = {
    id: string;
    date: string;
    date_label: string;
    schedule_time?: string | null;
    reply: string;
    blocks: Block[];
    suggestions: string[];
    engine: string;
    updated_at?: string | null;
};

export type OpenAssistantDetail = {
    expand?: boolean;
    prompt?: string;
    showBriefing?: Briefing;
    /** Buka laporan harian terbaru (dipakai notifikasi jadwal 07:00 / 17:00). */
    openLatestBriefing?: boolean;
};

export const OPEN_ASSISTANT_EVENT = "junso:open-assistant";

export function openAssistantPanel(detail: OpenAssistantDetail = {}): void {
    if (typeof window === "undefined") return;
    window.dispatchEvent(
        new CustomEvent<OpenAssistantDetail>(OPEN_ASSISTANT_EVENT, { detail }),
    );
}

export function formatShortDate(isoDate: string): string {
    if (!isoDate) return "";
    const parts = isoDate.split("-");
    if (parts.length !== 3) return isoDate;
    const months = [
        "Jan",
        "Feb",
        "Mar",
        "Apr",
        "Mei",
        "Jun",
        "Jul",
        "Agu",
        "Sep",
        "Okt",
        "Nov",
        "Des",
    ];
    const mIdx = Number(parts[1]) - 1;
    const day = Number(parts[2]);
    if (Number.isNaN(mIdx) || Number.isNaN(day) || !months[mIdx]) {
        return isoDate;
    }
    return `${day} ${months[mIdx]}`;
}

export function formatTimeWib(iso: string | null | undefined): string | null {
    if (!iso) return null;
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return null;
    return d.toLocaleTimeString("id-ID", {
        hour: "2-digit",
        minute: "2-digit",
        hour12: false,
    });
}

export function engineLabel(engine?: string | null): {
    label: string;
    ai: boolean;
} {
    const e = (engine ?? "").toLowerCase().trim();
    if (e.includes("gemini")) return { label: "Gemini AI", ai: true };
    if (e.includes("openai") || e.includes("gpt"))
        return { label: "OpenAI", ai: true };
    if (e === "" || e === "local" || e === "rules" || e === "fallback") {
        return { label: "Analisis CRM", ai: false };
    }
    return { label: "AI Aktif", ai: true };
}

/* ------------------------------------------------------------------ */
/* Rich Markdown Renderer (clean corporate icons, headings, lists)     */
/* ------------------------------------------------------------------ */

type CalloutMatch = {
    icon: React.ComponentType<{ className?: string }>;
    badgeCls: string;
    text: string;
};

function matchLeadingEmojiCallout(line: string): CalloutMatch | null {
    const map: Array<{
        prefix: RegExp;
        icon: React.ComponentType<{ className?: string }>;
        badgeCls: string;
    }> = [
        {
            prefix: /^📊\s*/,
            icon: BarChart3,
            badgeCls: "text-navy",
        },
        {
            prefix: /^🎬\s*/,
            icon: Video,
            badgeCls: "text-text-secondary",
        },
        {
            prefix: /^🎯\s*/,
            icon: Target,
            badgeCls: "text-navy",
        },
        {
            prefix: /^💰\s*/,
            icon: Wallet,
            badgeCls: "text-success",
        },
        {
            prefix: /^📈\s*/,
            icon: TrendingUp,
            badgeCls: "text-success",
        },
        {
            prefix: /^📦\s*/,
            icon: Package,
            badgeCls: "text-amber-700",
        },
        {
            prefix: /^⚠️?\s*/,
            icon: AlertTriangle,
            badgeCls: "text-amber-700",
        },
    ];

    for (const item of map) {
        if (item.prefix.test(line)) {
            return {
                icon: item.icon,
                badgeCls: item.badgeCls,
                text: line.replace(item.prefix, "").trim(),
            };
        }
    }
    return null;
}

export function stripLeadingEmojis(text: string): string {
    return text
        .replace(/[📊🎬🎯💰📈📦⚠️✅🔥💡]/g, "")
        .replace(/\s+/g, " ")
        .trim();
}

export function AssistantRichText({
    text,
    compact = false,
}: {
    text: string;
    compact?: boolean;
}) {
    const lines = text.replace(/\r\n/g, "\n").split("\n");
    const nodes: React.ReactNode[] = [];
    let i = 0;
    let section = 0;
    // Laporan panjang (>= 2 judul ##) ditampilkan sebagai seksi bernomor.
    const sectioned =
        !compact && lines.filter((l) => /^##\s+/.test(l.trim())).length >= 2;

    while (i < lines.length) {
        const raw = lines[i];
        const trimmed = raw.trim();

        if (!trimmed) {
            i++;
            continue;
        }

        // Heading: #, ##, ###
        const headingMatch = trimmed.match(/^(#{1,3})\s+(.+)$/);
        if (headingMatch) {
            const level = headingMatch[1].length;
            if (sectioned && level === 2) {
                section++;
                nodes.push(
                    <h4
                        key={`h-${i}`}
                        className={`flex items-baseline gap-2.5 text-[15px] font-semibold tracking-[-0.015em] text-text-primary ${
                            section > 1
                                ? "mt-5 border-t border-border-subtle pt-4"
                                : ""
                        }`}
                    >
                        <span className="shrink-0 text-[13px] font-medium text-text-muted tabular-nums">
                            {String(section).padStart(2, "0")}.
                        </span>
                        <span>
                            {renderInline(stripLeadingEmojis(headingMatch[2]))}
                        </span>
                    </h4>,
                );
                i++;
                continue;
            }
            nodes.push(
                <h4
                    key={`h-${i}`}
                    className={`font-semibold tracking-[-0.012em] text-text-primary ${
                        level === 1
                            ? "pt-1 text-[16px]"
                            : "pt-2 text-[14.5px]"
                    }`}
                >
                    {renderInline(stripLeadingEmojis(headingMatch[2]))}
                </h4>,
            );
            i++;
            continue;
        }

        // Structured emoji-led highlight line -> clean editorial row without pastel icon boxes
        const callout = matchLeadingEmojiCallout(trimmed);
        if (callout) {
            const Icon = callout.icon;
            nodes.push(
                <div
                    key={`co-${i}`}
                    className="flex items-start gap-2.5 border-l-2 border-border-subtle py-1 pl-3"
                >
                    <Icon
                        className={`mt-1 h-4 w-4 shrink-0 ${callout.badgeCls}`}
                    />
                    <p
                        className={`junso-prose min-w-0 flex-1 ${compact ? "text-[13.5px] sm:text-[13px]" : "text-[14px]"} leading-[1.6] text-text-primary`}
                    >
                        {renderInline(callout.text)}
                    </p>
                </div>,
            );
            i++;
            continue;
        }

        // Unordered list: -, *, •
        if (/^([-*•])\s+/.test(trimmed)) {
            const items: Array<{ text: string; sub: boolean }> = [];
            while (i < lines.length && /^([-*•])\s+/.test(lines[i].trim())) {
                items.push({
                    text: lines[i].trim().replace(/^([-*•])\s+/, ""),
                    sub: /^\s+/.test(lines[i]),
                });
                i++;
            }
            nodes.push(
                <ul
                    key={`ul-${i}`}
                    className="junso-prose space-y-1.5 pl-0.5 text-[14px] leading-[1.6] text-text-secondary"
                >
                    {items.map((item, idx) => (
                        <li
                            key={idx}
                            className={`flex items-start gap-2.5 ${item.sub ? "pl-5" : ""}`}
                        >
                            <span
                                className={`mt-2.5 shrink-0 rounded-full ${item.sub ? "h-1 w-1 bg-text-muted/60" : "h-1.5 w-1.5 bg-navy/50"}`}
                            />
                            <span className="min-w-0 flex-1">
                                {renderInline(item.text)}
                            </span>
                        </li>
                    ))}
                </ul>,
            );
            continue;
        }

        // Ordered list: 1. ...
        if (/^\d+[.)]\s+/.test(trimmed)) {
            const items: Array<{ num: string; body: string }> = [];
            while (i < lines.length && /^\d+[.)]\s+/.test(lines[i].trim())) {
                const m = lines[i].trim().match(/^(\d+)[.)]\s+(.+)$/);
                if (m) items.push({ num: m[1], body: m[2] });
                i++;
            }
            nodes.push(
                <ol
                    key={`ol-${i}`}
                    className="junso-prose space-y-2 text-[14px] leading-[1.6] text-text-secondary"
                >
                    {items.map((item, idx) => (
                        <li key={idx} className="flex items-baseline gap-2.5">
                            <span className="w-5 shrink-0 text-right text-[13px] font-medium text-text-muted tabular-nums">
                                {item.num}.
                            </span>
                            <span className="min-w-0 flex-1">
                                {renderInline(item.body)}
                            </span>
                        </li>
                    ))}
                </ol>,
            );
            continue;
        }

        // Regular paragraph
        const paraLines: string[] = [];
        while (
            i < lines.length &&
            lines[i].trim() !== "" &&
            !/^(#{1,3})\s+/.test(lines[i].trim()) &&
            !/^([-*•])\s+/.test(lines[i].trim()) &&
            !/^\d+[.)]\s+/.test(lines[i].trim()) &&
            !matchLeadingEmojiCallout(lines[i].trim())
        ) {
            paraLines.push(lines[i]);
            i++;
        }

        nodes.push(
            <p
                key={`p-${i}`}
                className={`junso-prose ${compact ? "text-[13.5px] sm:text-[13px]" : "text-[14px]"} leading-[1.6] text-text-secondary`}
            >
                {paraLines.map((line, idx) => (
                    <Fragment key={idx}>
                        {renderInline(line)}
                        {idx < paraLines.length - 1 && <br />}
                    </Fragment>
                ))}
            </p>,
        );
    }

    return <div className="space-y-2">{nodes}</div>;
}

function renderInline(line: string) {
    // Tebal boleh berisi *miring* di dalamnya (gaya tulisan AI); tanda bintang sisa dibuang.
    const parts = line.split(
        /(\*\*(?:(?!\*\*).)+\*\*|`[^`]+`|\*[^*\s][^*]*\*)/g,
    );
    return parts.map((part, i) => {
        if (part.startsWith("**") && part.endsWith("**") && part.length > 4) {
            return (
                <strong key={i} className="font-semibold text-text-primary">
                    {part.slice(2, -2).replace(/\*/g, "")}
                </strong>
            );
        }
        if (part.startsWith("`") && part.endsWith("`") && part.length > 2) {
            return (
                <code
                    key={i}
                    className="rounded-md border border-border-subtle bg-surface-muted px-1.5 py-px font-mono text-[11.5px] font-medium text-navy"
                >
                    {part.slice(1, -1)}
                </code>
            );
        }
        if (part.startsWith("*") && part.endsWith("*") && part.length > 2) {
            return (
                <em key={i} className="italic">
                    {part.slice(1, -1)}
                </em>
            );
        }
        return <Fragment key={i}>{part}</Fragment>;
    });
}

/* ------------------------------------------------------------------ */
/* Data dan Chart Blocks                                                 */
/* ------------------------------------------------------------------ */

const toneCardStyle: Record<string, { text: string; bar: string; bg: string }> =
    {
        danger: {
            text: "text-rose-700",
            bar: "bg-rose-500",
            bg: "bg-rose-50/50 border-rose-200/80",
        },
        warning: {
            text: "text-amber-800",
            bar: "bg-amber-500",
            bg: "bg-amber-50/50 border-amber-200/80",
        },
        positive: {
            text: "text-emerald-700",
            bar: "bg-emerald-500",
            bg: "bg-emerald-50/50 border-emerald-200/80",
        },
        info: {
            text: "text-navy",
            bar: "bg-navy",
            bg: "bg-indigo-50/50 border-indigo-200/80",
        },
    };

function formatValue(v: number, unit?: string) {
    if (unit === "rp") return formatRupiahCompact(v);
    const n = Number.isInteger(v)
        ? v.toLocaleString("id-ID")
        : v.toLocaleString("id-ID", { maximumFractionDigits: 2 });
    return unit ? `${n} ${unit}` : n;
}

function BlockShell({
    title,
    badge,
    children,
}: {
    title?: string;
    badge?: string;
    children: React.ReactNode;
}) {
    return (
        <div className="overflow-hidden rounded-[10px] border border-border-subtle bg-surface">
            {title && (
                <div className="flex items-center justify-between gap-2 border-b border-border-subtle px-4 py-3">
                    <p className="text-[14px] font-semibold tracking-[-0.012em] text-text-primary">
                        {title}
                    </p>
                    {badge && (
                        <span className="shrink-0 text-[12px] font-medium text-text-muted tabular-nums">
                            {badge}
                        </span>
                    )}
                </div>
            )}
            <div className="p-4">{children}</div>
        </div>
    );
}

export function AssistantBlockView({
    block,
    wide = false,
}: {
    block: Exclude<Block, FileBlock | ActionBlock>;
    wide?: boolean;
}) {
    switch (block.type) {
        case "stats": {
            const cols =
                wide && block.items.length >= 5
                    ? "grid-cols-2 sm:grid-cols-3 lg:grid-cols-5"
                    : wide && block.items.length >= 4
                      ? "grid-cols-2 sm:grid-cols-4"
                      : "grid-cols-2";
            return (
                <div className="overflow-hidden rounded-lg border border-border-subtle bg-surface">
                    <div className={`junso-kpi-grid grid gap-px bg-border-subtle ${cols}`}>
                        {block.items.map((s, i) => {
                            const style = s.tone ? toneCardStyle[s.tone] : null;
                            const isLastOdd =
                                i === block.items.length - 1 &&
                                block.items.length % 2 === 1;
                            const spanClass = isLastOdd
                                ? wide && block.items.length >= 5
                                    ? "col-span-2 sm:col-span-1"
                                    : !wide
                                      ? "col-span-2"
                                      : ""
                                : "";
                            return (
                                <div
                                    key={`${s.label}-${i}`}
                                    className={`min-w-0 bg-surface px-3 py-2.5 sm:px-4 sm:py-3 ${spanClass}`}
                                >
                                    <p className="truncate text-[12px] font-medium text-text-muted">
                                        {s.label}
                                    </p>
                                    <p
                                        className={`mt-1 break-words text-[16px] leading-snug font-semibold tracking-[-0.02em] tabular-nums sm:text-[20px] ${
                                            style
                                                ? style.text
                                                : "text-text-primary"
                                        }`}
                                    >
                                        {s.value}
                                    </p>
                                    {s.hint && (
                                        <p className="mt-1 truncate text-[12px] text-text-muted">
                                            {s.hint}
                                        </p>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </div>
            );
        }

        case "bar":
            return <AssistantBarChart block={block} />;

        case "line":
            return <AssistantLineChart block={block} wide={wide} />;

        case "funnel":
            return <AssistantFunnelChart block={block} />;

        case "table": {
            const platformDot = (label: string): string | null => {
                const l = label.toLowerCase();
                if (l.includes("junso")) return "#09103a";
                if (l.includes("shopee")) return "#ee4d2d";
                if (l.includes("tiktok")) return "#111827";
                if (l.includes("meta") || l.includes("instagram"))
                    return "#c8102e";
                if (l.includes("affiliate")) return "#c8102e";
                if (l.includes("offline") || l.includes("event"))
                    return "#64748b";
                return null;
            };
            const isLiveTable = (block.title ?? "")
                .toLowerCase()
                .includes("live");
            return (
                <BlockShell
                    title={block.title}
                    badge={`${block.rows.length} ${isLiveTable ? "sesi" : "baris"}`}
                >
                    <div
                        role="region"
                        aria-label={block.title || "Tabel data laporan"}
                        tabIndex={0}
                        className="-mx-4 -my-1 overflow-x-auto px-4 focus-visible:outline-none"
                    >
                        <table className="w-full text-[13px] tabular-nums">
                            <thead>
                                <tr className="border-b border-border-subtle text-left text-[12px] font-medium text-text-muted">
                                    {block.columns.map((c, i) => (
                                        <th
                                            key={c}
                                            className={`pb-2.5 whitespace-nowrap ${i > 0 ? "pl-3 text-right" : ""}`}
                                        >
                                            {c}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-border-subtle">
                                {block.rows.map((r, i) => (
                                    <tr
                                        key={i}
                                        className="transition-colors duration-150 hover:bg-surface-muted/50"
                                    >
                                        {r.map((cell, j) => {
                                            const dot =
                                                j === 0
                                                    ? platformDot(cell)
                                                    : null;
                                            return (
                                                <td
                                                    key={j}
                                                    className={`py-3 align-middle ${
                                                        j === 0
                                                            ? "min-w-[140px] font-medium text-text-primary"
                                                            : "pl-3 text-right whitespace-nowrap text-text-primary"
                                                    }`}
                                                >
                                                    {j === 0 && dot ? (
                                                        <span className="inline-flex items-center gap-2">
                                                            <span
                                                                className="h-2.5 w-2.5 shrink-0 rounded-full"
                                                                style={{
                                                                    backgroundColor:
                                                                        dot,
                                                                }}
                                                            />
                                                            <span>{cell}</span>
                                                        </span>
                                                    ) : (
                                                        cell
                                                    )}
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </BlockShell>
            );
        }

        case "list": {
            const isStrategy = Boolean(
                (block.title ?? "")
                    .toLowerCase()
                    .match(
                        /strategi|langkah|rekomendasi|prioritas|aksi|saran|fokus/,
                    ),
            );
            return (
                <BlockShell
                    title={block.title}
                    badge={isStrategy ? "Prioritas" : undefined}
                >
                    <ul className="divide-y divide-border-subtle">
                        {block.items.map((it, i) => {
                            const Icon =
                                it.tone === "danger" || it.tone === "warning"
                                    ? AlertTriangle
                                    : it.tone === "positive"
                                      ? CheckCircle2
                                      : isStrategy
                                        ? Sparkles
                                        : Info;
                            const iconTone =
                                it.tone === "danger"
                                    ? "text-danger"
                                    : it.tone === "warning"
                                      ? "text-amber-700"
                                      : it.tone === "positive"
                                        ? "text-success"
                                        : "text-text-muted";
                            return (
                                <li
                                    key={i}
                                    className="flex items-start gap-2.5 py-2.5 text-[13.5px] leading-[1.55] text-text-primary first:pt-0 last:pb-0"
                                >
                                    {isStrategy ? (
                                        <span
                                            className={`mt-0.5 inline-flex h-5 w-5 shrink-0 items-center justify-center rounded border text-[11px] font-semibold tabular-nums ${
                                                it.tone === "danger"
                                                    ? "border-danger/30 bg-rose-50 text-danger"
                                                    : it.tone === "warning"
                                                      ? "border-amber-300 bg-[#FFFBEB] text-amber-800"
                                                      : "border-border-subtle bg-surface-muted text-navy"
                                            }`}
                                            title={
                                                it.tone === "danger"
                                                    ? "Mendesak"
                                                    : it.tone === "warning"
                                                      ? "Penting"
                                                      : undefined
                                            }
                                        >
                                            {i + 1}
                                        </span>
                                    ) : (
                                        <Icon
                                            className={`mt-1 h-4 w-4 shrink-0 ${iconTone}`}
                                        />
                                    )}
                                    <span className="junso-prose min-w-0 flex-1">
                                        {renderInline(it.text)}
                                    </span>
                                </li>
                            );
                        })}
                    </ul>
                </BlockShell>
            );
        }
    }
}

function AssistantFunnelChart({
    block,
}: {
    block: Extract<Block, { type: "funnel" }>;
}) {
    const steps = block.steps ?? [];
    if (steps.length === 0) return null;

    const firstVal = Math.max(1, steps[0].value);
    const lastVal = steps[steps.length - 1].value;
    const endToEndPct =
        steps[0].value > 0
            ? Math.round((lastVal / steps[0].value) * 1000) / 10
            : null;
    const stepColors = ["#09103A", "#1A2563", "#334155", "#15803D"];

    return (
        <BlockShell
            title={block.title ?? "Diagram Corong (Funnel)"}
            badge={
                endToEndPct !== null
                    ? `Konversi total ${endToEndPct.toLocaleString("id-ID")}%`
                    : `${steps.length} tahap`
            }
        >
            <ol className="space-y-3">
                {steps.map((step, idx) => {
                    const widthPct = Math.max(
                        step.value === 0 ? 0 : 6,
                        Math.min(100, (step.value / firstVal) * 100),
                    );
                    const prevVal = idx > 0 ? steps[idx - 1].value : null;
                    const stepRate =
                        prevVal !== null && prevVal > 0
                            ? Math.round((step.value / prevVal) * 1000) / 10
                            : null;
                    const isHeavyDrop = stepRate !== null && stepRate < 60;
                    const barColor =
                        stepColors[idx] ??
                        stepColors[stepColors.length - 1];

                    return (
                        <li key={`${step.label}-${idx}`}>
                            <div className="flex flex-wrap items-baseline justify-between gap-2 text-[13px]">
                                <div className="flex min-w-0 items-center gap-2">
                                    <span className="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded border border-border-subtle bg-surface-muted text-[11px] font-semibold text-navy tabular-nums">
                                        {idx + 1}
                                    </span>
                                    <span className="truncate font-medium text-text-primary">
                                        {step.label}
                                    </span>
                                </div>
                                <div className="flex shrink-0 items-center gap-2 tabular-nums">
                                    <span className="font-semibold text-text-primary">
                                        {formatValue(step.value, step.unit)}
                                    </span>
                                    {stepRate !== null && (
                                        <span
                                            className={`rounded px-1.5 py-0.5 text-[11px] font-medium ${
                                                isHeavyDrop
                                                    ? "bg-rose-50 text-danger"
                                                    : "bg-surface-muted text-text-secondary"
                                            }`}
                                        >
                                            {stepRate.toLocaleString("id-ID")}%
                                            dari tahap lalu
                                        </span>
                                    )}
                                </div>
                            </div>
                            <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-surface-muted">
                                <div
                                    className="h-full rounded-full transition-all duration-300"
                                    style={{
                                        width: `${widthPct}%`,
                                        backgroundColor: isHeavyDrop
                                            ? "#C8102E"
                                            : barColor,
                                    }}
                                />
                            </div>
                        </li>
                    );
                })}
            </ol>
        </BlockShell>
    );
}

function AssistantBarChart({
    block,
}: {
    block: Extract<Block, { type: "bar" }>;
}) {
    const max = Math.max(1, ...block.items.map((i) => Math.abs(i.value)));
    const total = block.items.reduce((acc, i) => acc + Math.max(0, i.value), 0);

    return (
        <BlockShell title={block.title}>
            <ul className="space-y-2.5">
                {block.items.map((it) => {
                    const color =
                        it.color ??
                        (it.tone === "danger"
                            ? "#b42318"
                            : it.tone === "warning"
                              ? "#d97706"
                              : it.tone === "positive"
                                ? "#15803d"
                                : it.value < 0
                                  ? "#b42318"
                                  : "#09103a");
                    const pct =
                        total > 0 && it.value > 0
                            ? Math.round((it.value / total) * 100)
                            : null;
                    return (
                        <li key={it.label}>
                            <div className="flex items-baseline justify-between gap-3 text-[13px]">
                                <span className="truncate font-medium text-text-primary">
                                    {it.label}
                                </span>
                                <span className="shrink-0 font-semibold text-text-primary tabular-nums">
                                    {block.unit === "rp"
                                        ? formatRupiah(it.value)
                                        : formatValue(it.value)}
                                    {pct !== null && block.items.length > 1 && (
                                        <span className="ml-1.5 text-[11.5px] font-normal text-text-muted">
                                            ({pct}%)
                                        </span>
                                    )}
                                </span>
                            </div>
                            <div className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-muted">
                                <div
                                    className="h-full rounded-full transition-all duration-300"
                                    style={{
                                        width: `${Math.max(it.value === 0 ? 0 : 3, (Math.abs(it.value) / max) * 100)}%`,
                                        backgroundColor: color,
                                    }}
                                />
                            </div>
                        </li>
                    );
                })}
            </ul>
        </BlockShell>
    );
}

/** Angka sumbu ringkas: 1,2 jt · 950 rb · 1.250 views. */
function axisValue(v: number, unit?: string): string {
    if (unit === "rp") return formatRupiahCompact(v);
    if (v >= 1_000_000)
        return `${(v / 1_000_000).toLocaleString("id-ID", { maximumFractionDigits: 1 })} jt`;
    if (v >= 10_000)
        return `${(v / 1_000).toLocaleString("id-ID", { maximumFractionDigits: 1 })} rb`;
    return Math.round(v).toLocaleString("id-ID");
}

/** Batas atas sumbu yang "bulat" (1, 2, 2.5, 5 × 10^n) agar garis bantu mudah dibaca. */
function niceCeil(v: number): number {
    if (v <= 0) return 1;
    const exp = Math.pow(10, Math.floor(Math.log10(v)));
    const f = v / exp;
    const nice = f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10;
    return nice * exp;
}

function AssistantLineChart({
    block,
    wide = false,
}: {
    block: Extract<Block, { type: "line" }>;
    wide?: boolean;
}) {
    const pts = block.points;
    const [activeIdx, setActiveIdx] = useState<number | null>(null);
    const gradId = useMemo(
        () => `asst-area-${Math.random().toString(36).slice(2, 7)}`,
        [],
    );

    if (pts.length === 0) {
        return (
            <BlockShell title={block.title}>
                <p className="py-6 text-center text-[12px] text-text-muted">
                    Belum ada data untuk periode ini.
                </p>
            </BlockShell>
        );
    }

    const W = 1000;
    const H = 400;
    const rawMax = Math.max(...pts.map((p) => p.value));
    const top = niceCeil(rawMax);
    const ticks = [top, top * 0.75, top * 0.5, top * 0.25, 0];
    const total = pts.reduce((a, p) => a + p.value, 0);
    const avg = total / pts.length;
    const peakIdx = pts.reduce(
        (best, p, i) => (p.value > pts[best].value ? i : best),
        0,
    );
    const last = pts[pts.length - 1];
    const prev = pts.length > 1 ? pts[pts.length - 2] : null;
    const change =
        prev && prev.value > 0
            ? Math.round(((last.value - prev.value) / prev.value) * 100)
            : null;

    const xPct = (i: number) =>
        pts.length === 1 ? 50 : 4 + (i / (pts.length - 1)) * 92;
    const yPct = (v: number) => 100 - (v / top) * 100;
    const coords = pts.map((p, i) => ({
        x: (xPct(i) / 100) * W,
        y: (yPct(p.value) / 100) * H,
    }));
    const path = coords
        .map(
            (c, i) =>
                `${i === 0 ? "M" : "L"}${c.x.toFixed(1)},${c.y.toFixed(1)}`,
        )
        .join(" ");
    const area = `${path} L${coords[coords.length - 1].x},${H} L${coords[0].x},${H} Z`;

    // Label nilai di atas titik bila titiknya sedikit; selebihnya lewat tooltip.
    const showValueLabels = pts.length <= 8;
    // Label sumbu X: semua bila ≤ 8 titik, selebihnya diberi jarak rata.
    const xStep = pts.length <= 8 ? 1 : Math.ceil(pts.length / 6);
    const active = activeIdx !== null ? pts[activeIdx] : null;

    return (
        <BlockShell title={block.title} badge={`${pts.length} titik data`}>
            <div className="mb-3.5 grid grid-cols-1 divide-y divide-border-subtle border-b border-border-subtle pb-3 text-[12px] sm:grid-cols-3 sm:divide-x sm:divide-y-0">
                <div className="pb-2 sm:pr-3 sm:pb-0">
                    <p className="text-text-muted">Total</p>
                    <p className="mt-0.5 text-[14px] font-semibold text-text-primary tabular-nums">
                        {formatValue(total, block.unit)}
                    </p>
                </div>
                <div className="py-2 sm:px-3 sm:py-0">
                    <p className="text-text-muted">Rata-rata</p>
                    <p className="mt-0.5 text-[14px] font-semibold text-text-primary tabular-nums">
                        {formatValue(Math.round(avg), block.unit)}
                    </p>
                </div>
                <div className="pt-2 sm:pt-0 sm:pl-3">
                    <p className="truncate text-text-muted">Terakhir ({last.label})</p>
                    <p className="mt-0.5 flex flex-wrap items-baseline gap-1.5 text-[14px] font-semibold text-text-primary tabular-nums">
                        {formatValue(last.value, block.unit)}
                        {change !== null && (
                            <span
                                className={`text-[11px] font-medium ${change >= 0 ? "text-success" : "text-[#E11D48]"}`}
                            >
                                {change >= 0 ? "▲" : "▼"} {Math.abs(change)}%
                            </span>
                        )}
                    </p>
                </div>
            </div>

            <div className="flex gap-2">
                {/* Sumbu Y */}
                <div
                    className={`relative w-12 shrink-0 ${wide ? "h-48" : "h-40"}`}
                    aria-hidden
                >
                    {ticks.map((t, i) => (
                        <span
                            key={i}
                            className="absolute right-0 -translate-y-1/2 text-[10px] text-text-muted tabular-nums"
                            style={{
                                top: `${(i / (ticks.length - 1)) * 100}%`,
                            }}
                        >
                            {axisValue(t, block.unit)}
                        </span>
                    ))}
                </div>

                <div className="min-w-0 flex-1">
                    <div
                        className={`relative ${wide ? "h-48" : "h-40"}`}
                        onMouseLeave={() => setActiveIdx(null)}
                    >
                        <svg
                            viewBox={`0 0 ${W} ${H}`}
                            preserveAspectRatio="none"
                            className="absolute inset-0 h-full w-full overflow-visible"
                            role="img"
                            aria-label={block.title}
                        >
                            <defs>
                                <linearGradient
                                    id={gradId}
                                    x1="0"
                                    x2="0"
                                    y1="0"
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
                                        stopOpacity="0"
                                    />
                                </linearGradient>
                            </defs>
                            {ticks.map((_, i) => (
                                <line
                                    key={i}
                                    x1="0"
                                    x2={W}
                                    y1={(i / (ticks.length - 1)) * H}
                                    y2={(i / (ticks.length - 1)) * H}
                                    stroke={
                                        i === ticks.length - 1
                                            ? "#CBD2DF"
                                            : "#E3E7EF"
                                    }
                                    vectorEffect="non-scaling-stroke"
                                />
                            ))}
                            {avg > 0 && pts.length > 2 && (
                                <line
                                    x1="0"
                                    x2={W}
                                    y1={(yPct(avg) / 100) * H}
                                    y2={(yPct(avg) / 100) * H}
                                    stroke="#d97706"
                                    strokeDasharray="6 6"
                                    vectorEffect="non-scaling-stroke"
                                />
                            )}
                            <path d={area} fill={`url(#${gradId})`} />
                            <path
                                d={path}
                                fill="none"
                                stroke="#09103a"
                                strokeWidth="2.25"
                                strokeLinejoin="round"
                                strokeLinecap="round"
                                vectorEffect="non-scaling-stroke"
                            />
                            {activeIdx !== null && (
                                <line
                                    x1={coords[activeIdx].x}
                                    x2={coords[activeIdx].x}
                                    y1="0"
                                    y2={H}
                                    stroke="#94a3b8"
                                    strokeDasharray="3 4"
                                    vectorEffect="non-scaling-stroke"
                                />
                            )}
                        </svg>

                        {/* Titik dan label nilai dalam HTML agar tidak ikut tertarik (bulat sempurna). */}
                        {pts.map((p, i) => {
                            const isPeak = i === peakIdx && p.value > 0;
                            const isActive = activeIdx === i;
                            return (
                                <Fragment key={`${p.label}-${i}`}>
                                    <span
                                        className={`pointer-events-none absolute -translate-x-1/2 -translate-y-1/2 rounded-full border-2 ${
                                            isPeak
                                                ? "h-2.5 w-2.5 border-white bg-[#c8102e]"
                                                : isActive
                                                  ? "h-3 w-3 border-navy bg-white"
                                                  : "h-2 w-2 border-navy bg-white"
                                        }`}
                                        style={{
                                            left: `${xPct(i)}%`,
                                            top: `${yPct(p.value)}%`,
                                        }}
                                    />
                                    {showValueLabels &&
                                        p.value > 0 &&
                                        !isActive && (
                                            <span
                                                className={`pointer-events-none absolute hidden -translate-x-1/2 text-[10px] font-semibold whitespace-nowrap tabular-nums sm:inline ${
                                                    isPeak
                                                        ? "text-[#c8102e]"
                                                        : "text-text-primary"
                                                }`}
                                                style={{
                                                    left: `${xPct(i)}%`,
                                                    top: `calc(${yPct(p.value)}% - 20px)`,
                                                }}
                                            >
                                                {axisValue(p.value, block.unit)}
                                            </span>
                                        )}
                                    <button
                                        type="button"
                                        aria-label={`${p.label}: ${formatValue(p.value, block.unit)}`}
                                        className="absolute top-0 h-full -translate-x-1/2 cursor-crosshair focus:outline-none"
                                        style={{
                                            left: `${xPct(i)}%`,
                                            width: `${92 / Math.max(1, pts.length)}%`,
                                        }}
                                        onMouseEnter={() => setActiveIdx(i)}
                                        onFocus={() => setActiveIdx(i)}
                                        onClick={() =>
                                            setActiveIdx((prev) =>
                                                prev === i ? null : i,
                                            )
                                        }
                                    />
                                </Fragment>
                            );
                        })}

                        {active && activeIdx !== null && (
                            <div
                                className="pointer-events-none absolute z-10 -translate-x-1/2 rounded-lg bg-navy px-2.5 py-1.5 text-[11px] whitespace-nowrap text-white shadow-lg"
                                style={{
                                    left: `${Math.min(82, Math.max(18, xPct(activeIdx)))}%`,
                                    top:
                                        yPct(active.value) < 28
                                            ? `calc(${yPct(active.value)}% + 14px)`
                                            : `calc(${yPct(active.value)}% - 46px)`,
                                }}
                            >
                                <p className="text-white/70">{active.label}</p>
                                <p className="font-bold tabular-nums">
                                    {block.unit === "rp"
                                        ? formatRupiah(active.value)
                                        : formatValue(active.value, block.unit)}
                                </p>
                            </div>
                        )}
                    </div>

                    {/* Sumbu X */}
                    <div className="relative mt-2 h-4 text-[10.5px] text-text-muted tabular-nums">
                        {pts.map((p, i) =>
                            i % xStep === 0 || i === pts.length - 1 ? (
                                <span
                                    key={i}
                                    className={`absolute -translate-x-1/2 whitespace-nowrap ${activeIdx === i ? "font-semibold text-text-primary" : ""}`}
                                    style={{ left: `${xPct(i)}%` }}
                                >
                                    {p.label}
                                </span>
                            ) : null,
                        )}
                    </div>
                </div>
            </div>

            <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-border-subtle/70 pt-2 text-[10.5px] text-text-muted">
                <span className="inline-flex items-center gap-1.5">
                    <span className="h-0.5 w-4 rounded bg-navy" />{" "}
                    {block.title ?? "Nilai"}
                </span>
                {avg > 0 && pts.length > 2 && (
                    <span className="inline-flex items-center gap-1.5">
                        <span className="h-0 w-4 border-t-2 border-dashed border-amber-600" />
                        Rata-rata {formatValue(Math.round(avg), block.unit)}
                    </span>
                )}
                {pts[peakIdx].value > 0 && (
                    <span className="inline-flex items-center gap-1.5">
                        <span className="h-2.5 w-2.5 rounded-full bg-[#c8102e]" />
                        Puncak {pts[peakIdx].label}:{" "}
                        {formatValue(pts[peakIdx].value, block.unit)}
                    </span>
                )}
            </div>
        </BlockShell>
    );
}
