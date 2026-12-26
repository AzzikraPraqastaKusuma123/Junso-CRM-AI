import {
    AlertTriangle,
    ArrowRight,
    BarChart3,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    Compass,
    ExternalLink,
    Layers,
    Package,
    Play,
    Radio,
    Sparkles,
    Tag,
    Video,
} from "lucide-react";
import { useMemo, useState } from "react";
import { renderInline, VideoCard } from "./rich-message";
import { cleanUrl, isShortTikTok, videosInText } from "./video-links";

type CategoryMeta = {
    label: string;
    tone: "live" | "content" | "report" | "alert" | "ops";
};

type ParsedSection =
    | { kind: "quote"; text: string; label?: string }
    | { kind: "meta"; items: Array<{ label: string; value: string; isStatus?: boolean }> }
    | { kind: "metrics"; label: string; chips: string[] }
    | { kind: "callout"; variant: "analysis" | "action" | "info" | "warning" | "live_now"; label: string; text: string }
    | { kind: "list"; ordered: boolean; heading?: string; items: string[] }
    | { kind: "link"; label: string; url: string }
    | { kind: "footnote"; text: string }
    | { kind: "para"; text: string };

type ParsedBotMessage = {
    title: string;
    category: CategoryMeta;
    sections: ParsedSection[];
};

const BULLET_RE = /^\s*(?:[-•*]|\d{1,2}[.)])\s+/;
const ORDERED_RE = /^\s*\d{1,2}[.)]\s+/;

function detectCategory(firstLine: string): CategoryMeta {
    const low = firstLine.toLowerCase();
    if (low.startsWith("live dimulai") || low.startsWith("sedang live")) {
        return { label: "LIVE Aktif", tone: "live" };
    }
    if (low.startsWith("live ") || low.startsWith("analisis live")) {
        return { label: "LIVE", tone: "live" };
    }
    if (low.startsWith("gagal tayang")) {
        return { label: "Gagal Tayang", tone: "alert" };
    }
    if (low.startsWith("analisis konten")) {
        return { label: "Analisis Konten", tone: "content" };
    }
    if (
        low.startsWith("konten ") ||
        low.startsWith("draf konten") ||
        low.startsWith("video ") ||
        low.includes("baru tayang")
    ) {
        return { label: "Konten", tone: "content" };
    }
    if (low.startsWith("laporan harian") || low.startsWith("rekap aktivitas") || low.startsWith("ringkasan operasional")) {
        return { label: "Laporan", tone: "report" };
    }
    if (low.includes("stok kritis") || low.includes("paket macet") || low.includes("peringatan")) {
        return { label: "Perlu Cek", tone: "alert" };
    }
    if (low.includes("stok") || low.includes("paket") || low.includes("antrean") || low.includes("qc")) {
        return { label: "Operasional", tone: "ops" };
    }
    if (low.includes("affiliate")) {
        return { label: "Affiliate", tone: "ops" };
    }
    return { label: "Asisten Junso", tone: "report" };
}

function splitKeyValue(line: string, prefixes: string[]): { label: string; value: string } | null {
    for (const prefix of prefixes) {
        if (line.toLowerCase().startsWith(prefix.toLowerCase() + ":")) {
            return {
                label: prefix,
                value: line.slice(prefix.length + 1).trim(),
            };
        }
    }
    return null;
}

function parseBotMessage(raw: string): ParsedBotMessage {
    const lines = raw.replace(/\r\n?/g, "\n").split("\n");
    const nonEmptyIdx = lines.findIndex((l) => l.trim() !== "");
    const title = nonEmptyIdx >= 0 ? lines[nonEmptyIdx].trim() : "Pembaruan Asisten Junso";
    const category = detectCategory(title);
    const bodyLines = nonEmptyIdx >= 0 ? lines.slice(nonEmptyIdx + 1) : [];

    const sections: ParsedSection[] = [];
    let pendingListHeading: string | undefined;

    for (let i = 0; i < bodyLines.length; i++) {
        const line = bodyLines[i];
        const trimmed = line.trim();
        if (trimmed === "") {
            continue;
        }

        // 1. Live Now banner
        if (/^SEDANG LIVE\b/i.test(trimmed)) {
            sections.push({
                kind: "callout",
                variant: "live_now",
                label: "Sedang Berlangsung",
                text: trimmed.replace(/^SEDANG LIVE\s*[·:-]?\s*/i, ""),
            });
            continue;
        }

        // 2. Link Konten / Link LIVE
        const linkKv = splitKeyValue(trimmed, ["Link Konten", "Link LIVE", "Tautan"]);
        if (linkKv) {
            const urlMatch = linkKv.value.match(/https?:\/\/[^\s<>"'`]+/i);
            if (urlMatch) {
                sections.push({
                    kind: "link",
                    label: linkKv.label,
                    url: cleanUrl(urlMatch[0]),
                });
                continue;
            }
        }

        // 3. Caption quote ("...") atau Host: ...
        if (
            (trimmed.startsWith('"') && trimmed.includes('"', 1)) ||
            /^Host:\s+/i.test(trimmed)
        ) {
            if (/^Host:\s+/i.test(trimmed)) {
                sections.push({
                    kind: "quote",
                    label: "Host",
                    text: trimmed.replace(/^Host:\s+/i, ""),
                });
            } else {
                sections.push({
                    kind: "quote",
                    text: trimmed,
                });
            }
            continue;
        }

        // 4. Meta strip: Pilar: ... · Durasi: ... · Status: ...
        if (/^Pilar:\s+/i.test(trimmed)) {
            const parts = trimmed.split(/\s*·\s*/).filter(Boolean);
            const items = parts.map((p) => {
                const idx = p.indexOf(":");
                if (idx > 0) {
                    const label = p.slice(0, idx).trim();
                    const value = p.slice(idx + 1).trim();
                    return {
                        label,
                        value,
                        isStatus: label.toLowerCase() === "status",
                    };
                }
                return { label: "Info", value: p.trim() };
            });
            sections.push({ kind: "meta", items });
            continue;
        }

        // 5. Structured metric strip (Data Konten:, Data LIVE:, atau baris Durasi ... · Penonton ...)
        const dataKv = splitKeyValue(trimmed, ["Data Konten", "Data LIVE"]);
        if (dataKv) {
            const chips = dataKv.value
                .split(/\s*·\s*/)
                .map((c) => c.trim())
                .filter(Boolean);
            if (chips.length > 0) {
                sections.push({ kind: "metrics", label: dataKv.label, chips });
                continue;
            }
        }
        if (/^Durasi\s+.+\s*·\s*Penonton\s+/i.test(trimmed)) {
            const chips = trimmed
                .split(/\s*·\s*/)
                .map((c) => c.trim())
                .filter(Boolean);
            sections.push({ kind: "metrics", label: "Ringkasan Sesi", chips });
            continue;
        }

        // 6. Analysis / Action / Traffic / Pinned / Warning callouts
        const analysisKv = splitKeyValue(trimmed, [
            "Analisis Konten",
            "Analisis LIVE",
            "Kesimpulan Analisis",
            "Kesimpulan",
        ]);
        if (analysisKv) {
            sections.push({
                kind: "callout",
                variant: "analysis",
                label: analysisKv.label,
                text: analysisKv.value,
            });
            continue;
        }

        const actionKv = splitKeyValue(trimmed, ["Saran Aksi", "Target acuan", "Langkah Berikutnya"]);
        if (actionKv) {
            sections.push({
                kind: "callout",
                variant: "action",
                label: actionKv.label,
                text: actionKv.value,
            });
            continue;
        }

        const warnKv = splitKeyValue(trimmed, ["Perhatian Funnel", "Alasan"]);
        if (warnKv) {
            sections.push({
                kind: "callout",
                variant: "warning",
                label: warnKv.label,
                text: warnKv.value,
            });
            continue;
        }

        const infoKv = splitKeyValue(trimmed, ["Sumber Trafik", "Produk Pin", "File", "Status"]);
        if (infoKv) {
            sections.push({
                kind: "callout",
                variant: "info",
                label: infoKv.label,
                text: infoKv.value,
            });
            continue;
        }

        // 7. Footnote / catatan privasi omzet
        if (
            /^Omzet tidak ditampilkan/i.test(trimmed) ||
            /^Catatan:/i.test(trimmed) ||
            /^Ketik\s+`/i.test(trimmed) ||
            /^Buka menu\s+/i.test(trimmed)
        ) {
            sections.push({ kind: "footnote", text: trimmed });
            continue;
        }

        // 8. Ordered or bullet list
        if (BULLET_RE.test(line)) {
            const ordered = ORDERED_RE.test(line);
            const item = line.replace(BULLET_RE, "").trim();
            const last = sections[sections.length - 1];
            if (last && last.kind === "list" && last.ordered === ordered && !pendingListHeading) {
                last.items.push(item);
            } else {
                sections.push({
                    kind: "list",
                    ordered,
                    heading: pendingListHeading,
                    items: [item],
                });
                pendingListHeading = undefined;
            }
            continue;
        }

        // Continuation line inside list
        const prev = sections[sections.length - 1];
        if (prev?.kind === "list" && /^\s{2,}/.test(line)) {
            prev.items[prev.items.length - 1] += ` ${trimmed}`;
            continue;
        }

        // Short heading before a list (e.g., "Konten Terbaru:", "Siap Dikemas: ...")
        const nextLine = bodyLines.slice(i + 1).find((l) => l.trim() !== "") ?? "";
        if (
            BULLET_RE.test(nextLine) &&
            trimmed.length <= 64 &&
            !trimmed.includes("http")
        ) {
            pendingListHeading = trimmed.replace(/:$/, "");
            continue;
        }

        sections.push({ kind: "para", text: trimmed });
    }

    return { title, category, sections };
}

function statusPillClass(value: string): string {
    const low = value.toLowerCase();
    if (low.includes("bintang") || low.includes("konversi efisien")) {
        return "border-emerald-200 bg-emerald-50 text-[#15803D]";
    }
    if (low.includes("sepi beli") || low.includes("uji hook") || low.includes("kritis")) {
        return "border-amber-200 bg-[#FFFBEB] text-[#B42318]";
    }
    if (low.includes("hangat") || low.includes("luas")) {
        return "border-navy/20 bg-navy/[0.06] text-navy";
    }
    return "border-border-subtle bg-surface-muted text-text-secondary";
}

function categoryBadgeClass(tone: CategoryMeta["tone"]): string {
    switch (tone) {
        case "live":
            return "border-rose-200 bg-rose-50 text-[#C8102E]";
        case "content":
            return "border-navy/20 bg-navy/[0.06] text-navy";
        case "alert":
            return "border-amber-200 bg-[#FFFBEB] text-[#B42318]";
        case "ops":
            return "border-border-subtle bg-surface-muted text-text-secondary";
        default:
            return "border-border-subtle bg-surface-muted text-navy";
    }
}

function CategoryIcon({ tone }: { tone: CategoryMeta["tone"] }) {
    switch (tone) {
        case "live":
            return <Radio className="h-3 w-3 shrink-0" />;
        case "content":
            return <Video className="h-3 w-3 shrink-0" />;
        case "alert":
            return <AlertTriangle className="h-3 w-3 shrink-0" />;
        case "ops":
            return <Package className="h-3 w-3 shrink-0" />;
        default:
            return <BarChart3 className="h-3 w-3 shrink-0" />;
    }
}

function renderListItemText(item: string) {
    // Sorot label di depan tanda ":" (mis. "Penjualan: ...", "Konten: ...", "Stok: ...")
    const match = item.match(/^([^:]{2,36}):\s+(.+)$/);
    if (match && !match[1].includes("http")) {
        return (
            <>
                <span className="font-semibold text-text-primary">
                    {match[1]}:
                </span>{" "}
                <span className="text-text-secondary">
                    {renderInline(match[2], "light")}
                </span>
            </>
        );
    }
    return (
        <span className="text-text-primary">{renderInline(item, "light")}</span>
    );
}

function shortHost(url: string): string {
    try {
        const u = new URL(url);
        const host = u.hostname.replace(/^www\./, "");
        if (host.includes("tiktok")) return "Buka di TikTok";
        if (host.includes("instagram")) return "Buka di Instagram";
        if (host.includes("facebook") || host.includes("fb.com")) return "Buka di Facebook";
        if (host.includes("threads")) return "Buka di Threads";
        if (host.includes("shopee")) return "Buka di Shopee";
        return `Buka ${host}`;
    } catch {
        return "Buka Tautan";
    }
}

/**
 * Renderer kartu terstruktur untuk pesan otomatis Asisten Junso di NOT, Not Timeline,
 * dan feed pembaruan pada AI Asisten luar grup.
 * Mengikuti JUNSO Design System (#09103A, #FFFFFF, #F4F6FA, #E3E7EF, tabular-nums).
 */
export function AssistantBotMessage({
    text,
    collapseAfter = 18,
    showVideos = true,
    compact = false,
    className = "",
}: {
    text: string;
    collapseAfter?: number;
    showVideos?: boolean;
    compact?: boolean;
    className?: string;
}) {
    const parsed = useMemo(() => parseBotMessage(text), [text]);
    const videos = useMemo(
        () => (showVideos ? videosInText(text) : []),
        [text, showVideos],
    );
    const shortLinks = useMemo(
        () =>
            showVideos
                ? Array.from(
                      new Set(
                          (text.match(/https?:\/\/[^\s<>"'`]+/gi) ?? [])
                              .map(cleanUrl)
                              .filter(isShortTikTok),
                      ),
                  )
                : [],
        [text, showVideos],
    );

    const lineCount = text.split("\n").length;
    const isLong =
        collapseAfter > 0 && (lineCount > collapseAfter || text.length > 1150);
    const [expanded, setExpanded] = useState(false);
    const collapsed = isLong && !expanded;

    return (
        <div className={`space-y-2.5 text-left ${className}`}>
            {/* Judul dan Kategori Kartu */}
            <div className="flex flex-wrap items-center gap-2">
                <span
                    className={`inline-flex shrink-0 items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-semibold ${categoryBadgeClass(parsed.category.tone)}`}
                >
                    <CategoryIcon tone={parsed.category.tone} />
                    {parsed.category.label}
                </span>
                <h4 className="min-w-0 flex-1 text-[13.5px] font-semibold leading-snug text-text-primary">
                    {parsed.title}
                </h4>
            </div>

            {/* Isi Terstruktur */}
            {parsed.sections.length > 0 && (
                <div
                    className={`relative space-y-2.5 text-[13px] leading-relaxed ${
                        collapsed ? "max-h-72 overflow-hidden" : ""
                    }`}
                >
                    {parsed.sections.map((sec, idx) => {
                        if (sec.kind === "quote") {
                            return (
                                <div
                                    key={idx}
                                    className="border-l-2 border-navy/30 pl-3 text-[13px] font-medium leading-snug text-text-primary"
                                >
                                    {sec.label && (
                                        <span className="mr-1.5 text-[11.5px] font-semibold text-text-muted">
                                            {sec.label}:
                                        </span>
                                    )}
                                    {renderInline(sec.text, "light")}
                                </div>
                            );
                        }

                        if (sec.kind === "meta") {
                            return (
                                <div
                                    key={idx}
                                    className="flex flex-wrap items-center gap-1.5"
                                >
                                    {sec.items.map((it, j) => (
                                        <span
                                            key={j}
                                            className={`inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11.5px] tabular-nums ${
                                                it.isStatus
                                                    ? `font-semibold ${statusPillClass(it.value)}`
                                                    : "border-border-subtle bg-surface-muted/70 text-text-secondary"
                                            }`}
                                        >
                                            {!it.isStatus && (
                                                <span className="text-text-muted">
                                                    {it.label}:
                                                </span>
                                            )}
                                            <span
                                                className={
                                                    it.isStatus
                                                        ? ""
                                                        : "font-medium text-text-primary"
                                                }
                                            >
                                                {it.value}
                                            </span>
                                        </span>
                                    ))}
                                </div>
                            );
                        }

                        if (sec.kind === "metrics") {
                            return (
                                <div
                                    key={idx}
                                    className="rounded-lg border border-border-subtle bg-surface-muted/45 px-3 py-2"
                                >
                                    <p className="mb-1.5 flex items-center gap-1.5 text-[11px] font-semibold text-text-muted">
                                        <BarChart3 className="h-3 w-3 text-navy" />
                                        {sec.label}
                                    </p>
                                    <div className="flex flex-wrap gap-1.5 tabular-nums">
                                        {sec.chips.map((chip, j) => (
                                            <span
                                                key={j}
                                                className="inline-flex items-center rounded-md border border-border-subtle bg-surface px-2 py-0.5 text-[12px] font-medium text-text-primary"
                                            >
                                                {chip}
                                            </span>
                                        ))}
                                    </div>
                                </div>
                            );
                        }

                        if (sec.kind === "callout") {
                            if (sec.variant === "live_now") {
                                return (
                                    <div
                                        key={idx}
                                        className="rounded-lg border border-rose-200 bg-rose-50/70 px-3 py-2 text-[12.5px] text-text-primary"
                                    >
                                        <p className="mb-0.5 flex items-center gap-1.5 text-[11px] font-semibold text-[#C8102E]">
                                            <span className="h-1.5 w-1.5 rounded-full bg-[#C8102E]" />
                                            {sec.label}
                                        </p>
                                        <p className="leading-relaxed tabular-nums">
                                            {renderInline(sec.text, "light")}
                                        </p>
                                    </div>
                                );
                            }

                            if (sec.variant === "analysis") {
                                return (
                                    <div
                                        key={idx}
                                        className="rounded-lg border border-border-subtle border-l-[3px] border-l-navy bg-[#F4F6FA] px-3 py-2.5"
                                    >
                                        <p className="mb-1 flex items-center gap-1.5 text-[11.5px] font-semibold text-navy">
                                            <Sparkles className="h-3.5 w-3.5 shrink-0" />
                                            {sec.label}
                                        </p>
                                        <p className="text-[13px] leading-relaxed text-text-primary tabular-nums">
                                            {renderInline(sec.text, "light")}
                                        </p>
                                    </div>
                                );
                            }

                            if (sec.variant === "action") {
                                return (
                                    <div
                                        key={idx}
                                        className="rounded-lg border border-emerald-200/80 bg-emerald-50/45 px-3 py-2.5"
                                    >
                                        <p className="mb-1 flex items-center gap-1.5 text-[11.5px] font-semibold text-[#15803D]">
                                            <CheckCircle2 className="h-3.5 w-3.5 shrink-0" />
                                            {sec.label}
                                        </p>
                                        <p className="text-[13px] leading-relaxed text-text-primary">
                                            {renderInline(sec.text, "light")}
                                        </p>
                                    </div>
                                );
                            }

                            if (sec.variant === "warning") {
                                return (
                                    <div
                                        key={idx}
                                        className="rounded-lg border border-amber-200 bg-[#FFFBEB] px-3 py-2"
                                    >
                                        <p className="mb-0.5 flex items-center gap-1.5 text-[11.5px] font-semibold text-[#B42318]">
                                            <AlertTriangle className="h-3.5 w-3.5 shrink-0" />
                                            {sec.label}
                                        </p>
                                        <p className="text-[12.5px] leading-relaxed text-text-primary">
                                            {renderInline(sec.text, "light")}
                                        </p>
                                    </div>
                                );
                            }

                            const InfoIcon =
                                sec.label.toLowerCase().includes("trafik")
                                    ? Compass
                                    : sec.label.toLowerCase().includes("produk")
                                      ? Tag
                                      : Layers;
                            return (
                                <div
                                    key={idx}
                                    className="flex items-start gap-2 rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[12.5px]"
                                >
                                    <InfoIcon className="mt-0.5 h-3.5 w-3.5 shrink-0 text-navy" />
                                    <div className="min-w-0 flex-1 leading-relaxed tabular-nums">
                                        <span className="font-semibold text-text-primary">
                                            {sec.label}:
                                        </span>{" "}
                                        <span className="text-text-secondary">
                                            {renderInline(sec.text, "light")}
                                        </span>
                                    </div>
                                </div>
                            );
                        }

                        if (sec.kind === "list") {
                            return (
                                <div
                                    key={idx}
                                    className="overflow-hidden rounded-lg border border-border-subtle bg-surface"
                                >
                                    {sec.heading && (
                                        <div className="border-b border-border-subtle bg-surface-muted/60 px-3 py-1.5 text-[11.5px] font-semibold text-navy">
                                            {sec.heading}
                                        </div>
                                    )}
                                    <ul className="divide-y divide-border-subtle/70">
                                        {sec.items.map((item, j) => (
                                            <li
                                                key={j}
                                                className="flex items-start gap-2.5 px-3 py-2 text-[12.5px] leading-relaxed tabular-nums"
                                            >
                                                <span className="mt-0.5 inline-flex h-4.5 min-w-[18px] shrink-0 items-center justify-center rounded bg-surface-muted px-1 text-[10.5px] font-semibold text-navy">
                                                    {sec.ordered ? j + 1 : "•"}
                                                </span>
                                                <div className="min-w-0 flex-1">
                                                    {renderListItemText(item)}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            );
                        }

                        if (sec.kind === "link") {
                            // Jika sudah dirender sebagai VideoCard di bawah, tampilkan tautan ringkas saja.
                            return (
                                <div key={idx} className="flex items-center">
                                    <a
                                        href={sec.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="inline-flex items-center gap-1.5 rounded-md border border-border-subtle bg-surface px-2.5 py-1.5 text-[12px] font-medium text-navy transition-colors hover:bg-surface-muted"
                                    >
                                        <ArrowRight className="h-3.5 w-3.5 shrink-0" />
                                        <span>{shortHost(sec.url)}</span>
                                        <ExternalLink className="h-3 w-3 shrink-0 opacity-70" />
                                    </a>
                                </div>
                            );
                        }

                        if (sec.kind === "footnote") {
                            return (
                                <p
                                    key={idx}
                                    className="border-t border-border-subtle/70 pt-2 text-[11.5px] leading-relaxed text-text-muted"
                                >
                                    {renderInline(sec.text, "light")}
                                </p>
                            );
                        }

                        return (
                            <p
                                key={idx}
                                className="text-[13px] leading-relaxed text-text-secondary"
                            >
                                {renderInline(sec.text, "light")}
                            </p>
                        );
                    })}

                    {collapsed && (
                        <div className="pointer-events-none absolute inset-x-0 bottom-0 h-14 bg-gradient-to-t from-white to-transparent" />
                    )}
                </div>
            )}

            {isLong && (
                <button
                    type="button"
                    onClick={() => setExpanded((v) => !v)}
                    className="inline-flex items-center gap-1 text-[12px] font-semibold text-navy hover:underline"
                >
                    {expanded ? (
                        <>
                            <ChevronUp className="h-3.5 w-3.5" />
                            Ringkas
                        </>
                    ) : (
                        <>
                            <ChevronDown className="h-3.5 w-3.5" />
                            Lihat selengkapnya
                        </>
                    )}
                </button>
            )}

            {videos.length > 0 && (
                <div className="pt-0.5 space-y-2">
                    {videos.map((v) => (
                        <VideoCard
                            key={v.url}
                            video={v}
                            tone="light"
                            compact={compact}
                        />
                    ))}
                </div>
            )}

            {videos.length === 0 && shortLinks.length > 0 && (
                <div className="space-y-1.5 pt-0.5">
                    {shortLinks.map((url) => (
                        <a
                            key={url}
                            href={url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="flex items-center gap-2 rounded-lg border border-border-subtle bg-surface-muted/70 px-3 py-2 text-[12px] font-semibold text-text-primary transition-colors hover:bg-surface-muted"
                        >
                            <Play className="h-3.5 w-3.5 text-navy" />
                            Tonton di TikTok
                            <ExternalLink className="ml-auto h-3.5 w-3.5 opacity-70" />
                        </a>
                    ))}
                </div>
            )}
        </div>
    );
}
