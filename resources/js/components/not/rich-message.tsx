import { ChevronDown, ChevronUp, ExternalLink, Play } from "lucide-react";
import { Fragment, useMemo, useState } from "react";
import type { ReactNode } from "react";
import {
    cleanUrl,
    detectVideo,
    isShortTikTok,
    PROVIDER_LABEL,
    videosInText,
} from "./video-links";
import type { VideoEmbed } from "./video-links";

type Tone = "light" | "dark";

type Block =
    | { kind: "heading"; text: string }
    | { kind: "list"; ordered: boolean; items: string[] }
    | { kind: "para"; text: string };

const BULLET = /^\s*(?:[-•*·]|\d{1,2}[.)])\s+/;
const ORDERED = /^\s*\d{1,2}[.)]\s+/;

/**
 * Pecah teks chat menjadi judul kecil, daftar poin, dan paragraf.
 * Baris pendek tanpa tanda baca yang diikuti poin, misalnya nama orang
 * seperti "Fahmi", dianggap judul kecil supaya pembagian tugas mudah dipindai.
 */
export function toBlocks(text: string): Block[] {
    const lines = text.replace(/\r\n?/g, "\n").split("\n");
    const blocks: Block[] = [];
    let para: string[] = [];

    const flushPara = () => {
        if (para.length > 0) {
            blocks.push({ kind: "para", text: para.join("\n") });
            para = [];
        }
    };

    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        const trimmed = line.trim();

        if (trimmed === "") {
            flushPara();
            continue;
        }

        if (BULLET.test(line)) {
            flushPara();
            const ordered = ORDERED.test(line);
            const item = line.replace(BULLET, "").trim();
            const last = blocks[blocks.length - 1];
            if (last && last.kind === "list" && last.ordered === ordered) {
                last.items.push(item);
            } else {
                blocks.push({ kind: "list", ordered, items: [item] });
            }
            continue;
        }

        const next = lines.slice(i + 1).find((l) => l.trim() !== "") ?? "";
        const words = trimmed.replace(/:$/, "").split(/\s+/);
        const looksLikeHeading =
            BULLET.test(next) &&
            trimmed.length <= 48 &&
            words.length <= 5 &&
            (/:$/.test(trimmed) || !/[.,!?;]$/.test(trimmed)) &&
            !/https?:\/\//i.test(trimmed);

        if (looksLikeHeading) {
            flushPara();
            blocks.push({ kind: "heading", text: trimmed.replace(/:$/, "") });
            continue;
        }

        // Teks lanjutan dari poin sebelumnya (baris terbungkus) tetap masuk poinnya.
        const last = blocks[blocks.length - 1];
        if (
            para.length === 0 &&
            last?.kind === "list" &&
            /^\s{2,}/.test(line)
        ) {
            last.items[last.items.length - 1] += ` ${trimmed}`;
            continue;
        }

        para.push(line);
    }
    flushPara();

    return blocks;
}

/** Link bisa diklik dan **tebal** dirender tebal. */
export function renderInline(text: string, tone: Tone): ReactNode[] {
    const out: ReactNode[] = [];
    const pattern = /(https?:\/\/[^\s<>"'`]+)|\*\*([^*\n]+)\*\*/g;
    let last = 0;
    let m: RegExpExecArray | null;
    let key = 0;

    while ((m = pattern.exec(text)) !== null) {
        if (m.index > last) out.push(text.slice(last, m.index));

        if (m[1]) {
            const url = cleanUrl(m[1]);
            const tail = m[1].slice(url.length);
            const video = detectVideo(url);
            out.push(
                <a
                    key={`l${key++}`}
                    href={url}
                    target="_blank"
                    rel="noopener noreferrer"
                    className={`break-all underline underline-offset-2 ${
                        tone === "dark"
                            ? "text-white decoration-white/60 hover:decoration-white"
                            : "text-navy decoration-navy/40 hover:decoration-navy"
                    }`}
                >
                    {video ? `${video.label}: ${shortUrl(url)}` : shortUrl(url)}
                </a>,
            );
            if (tail) out.push(tail);
        } else if (m[2]) {
            out.push(
                <strong key={`b${key++}`} className="font-semibold">
                    {m[2]}
                </strong>,
            );
        }
        last = m.index + m[0].length;
    }
    if (last < text.length) out.push(text.slice(last));

    return out;
}

function shortUrl(url: string): string {
    try {
        const u = new URL(url);
        const path =
            u.pathname.length > 28 ? `${u.pathname.slice(0, 26)}…` : u.pathname;
        return `${u.hostname.replace(/^www\./, "")}${path === "/" ? "" : path}`;
    } catch {
        return url;
    }
}

export function RichMessage({
    text,
    tone = "light",
    collapseAfter = 12,
    showVideos = true,
    className = "",
}: {
    text: string;
    tone?: Tone;
    /** Jumlah baris sebelum pesan panjang dilipat. 0 = tidak pernah dilipat. */
    collapseAfter?: number;
    showVideos?: boolean;
    className?: string;
}) {
    const blocks = useMemo(() => toBlocks(text), [text]);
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
        collapseAfter > 0 && (lineCount > collapseAfter || text.length > 900);
    const [expanded, setExpanded] = useState(false);
    const collapsed = isLong && !expanded;

    const headingCls = tone === "dark" ? "text-white" : "text-text-primary";
    const markerCls =
        tone === "dark" ? "marker:text-white/70" : "marker:text-text-muted";

    return (
        <div className={`min-w-0 max-w-full break-words [overflow-wrap:anywhere] ${className}`}>
            <div
                className={`relative min-w-0 space-y-1.5 text-[13.5px] leading-[1.45] ${
                    collapsed ? "max-h-64 overflow-hidden" : ""
                }`}
            >
                {blocks.map((b, i) => {
                    if (b.kind === "heading") {
                        return (
                            <p
                                key={i}
                                className={`pt-1 text-[13px] font-semibold first:pt-0 ${headingCls}`}
                            >
                                {renderInline(b.text, tone)}
                            </p>
                        );
                    }
                    if (b.kind === "list") {
                        const ListTag = b.ordered ? "ol" : "ul";
                        return (
                            <ListTag
                                key={i}
                                className={`space-y-0.5 pl-4 ${
                                    b.ordered ? "list-decimal" : "list-disc"
                                } ${markerCls}`}
                            >
                                {b.items.map((item, j) => (
                                    <li key={j} className="pl-0.5">
                                        {renderInline(item, tone)}
                                    </li>
                                ))}
                            </ListTag>
                        );
                    }
                    return (
                        <p key={i} className="whitespace-pre-wrap break-words [overflow-wrap:anywhere]">
                            {b.text.split("\n").map((ln, j, arr) => (
                                <Fragment key={j}>
                                    {renderInline(ln, tone)}
                                    {j < arr.length - 1 && <br />}
                                </Fragment>
                            ))}
                        </p>
                    );
                })}
                {collapsed && (
                    <div
                        className={`pointer-events-none absolute inset-x-0 bottom-0 h-14 ${
                            tone === "dark"
                                ? "bg-gradient-to-t from-black/25 to-transparent"
                                : "bg-gradient-to-t from-white to-transparent"
                        }`}
                    />
                )}
            </div>

            {isLong && (
                <button
                    type="button"
                    onClick={() => setExpanded((v) => !v)}
                    className={`mt-1.5 inline-flex items-center gap-1 text-xs font-semibold ${
                        tone === "dark"
                            ? "text-white/90 hover:text-white"
                            : "text-navy hover:underline"
                    }`}
                >
                    {expanded ? (
                        <>
                            <ChevronUp className="h-3.5 w-3.5" />
                            Ringkas
                        </>
                    ) : (
                        <>
                            <ChevronDown className="h-3.5 w-3.5" />
                            Lihat semua
                        </>
                    )}
                </button>
            )}

            {videos.length > 0 && (
                <div className="mt-2 space-y-2">
                    {videos.map((v) => (
                        <VideoCard key={v.url} video={v} tone={tone} />
                    ))}
                </div>
            )}

            {videos.length === 0 && shortLinks.length > 0 && (
                <div className="mt-2 space-y-1.5">
                    {shortLinks.map((url) => (
                        <a
                            key={url}
                            href={url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className={`flex items-center gap-2 rounded-xl border px-2.5 py-2 text-xs font-semibold ${
                                tone === "dark"
                                    ? "border-white/20 bg-white/10 text-white"
                                    : "border-border-subtle bg-surface-muted/70 text-text-primary"
                            }`}
                        >
                            <Play className="h-3.5 w-3.5" />
                            Tonton di TikTok
                            <ExternalLink className="ml-auto h-3.5 w-3.5 opacity-70" />
                        </a>
                    ))}
                </div>
            )}
        </div>
    );
}

/**
 * Kartu video: sampul dulu, pemutar baru dimuat saat diklik supaya chat
 * yang berisi banyak video tetap ringan dibuka.
 */
export function VideoCard({
    video,
    tone = "light",
    compact = false,
}: {
    video: VideoEmbed;
    tone?: Tone;
    compact?: boolean;
}) {
    const [playing, setPlaying] = useState(false);
    const frameCls =
        !playing && !video.thumbnail
            ? compact
                ? "h-[120px] w-[min(100%,220px)]"
                : "h-[164px] w-[min(100%,300px)]"
            : video.vertical
              ? compact
                  ? "aspect-[9/16] w-[112px] sm:w-[150px]"
                  : "aspect-[9/16] w-[min(100%,280px)]"
              : compact
                ? "aspect-video w-[min(100%,240px)]"
                : "aspect-video w-[min(100%,420px)]";

    return (
        <div
            className={`overflow-hidden rounded-[10px] border ${
                tone === "dark"
                    ? "border-white/20 bg-black/20"
                    : "border-border-subtle bg-surface"
            } inline-block max-w-full`}
        >
            <div className={`relative bg-[#0F172A] ${frameCls}`}>
                {playing ? (
                    video.provider === "file" ? (
                        <video
                            src={video.embedUrl}
                            controls
                            autoPlay
                            playsInline
                            className="absolute inset-0 h-full w-full"
                        />
                    ) : (
                        <iframe
                            src={video.embedUrl}
                            title={`${video.label} video`}
                            loading="lazy"
                            allow="encrypted-media; picture-in-picture; fullscreen; clipboard-write"
                            allowFullScreen
                            referrerPolicy="strict-origin-when-cross-origin"
                            className="absolute inset-0 h-full w-full border-0"
                        />
                    )
                ) : (
                    <button
                        type="button"
                        onClick={() => setPlaying(true)}
                        aria-label={`Putar video ${video.label}`}
                        className="group absolute inset-0 flex flex-col items-center justify-center gap-2.5 text-white"
                        style={
                            video.thumbnail
                                ? {
                                      backgroundImage: `url(${video.thumbnail})`,
                                      backgroundSize: "cover",
                                      backgroundPosition: "center",
                                  }
                                : undefined
                        }
                    >
                        {!video.thumbnail && (
                            <span
                                className={`absolute inset-0 ${providerBackdrop(video.provider)}`}
                            />
                        )}
                        <span className="absolute inset-0 bg-black/20 transition-colors duration-150 group-hover:bg-black/30" />
                        <span className="relative flex h-11 w-11 items-center justify-center rounded-full bg-white text-navy transition-colors duration-150 group-hover:bg-surface-muted">
                            <Play className="ml-0.5 h-4 w-4 fill-current" />
                        </span>
                        <span className="relative text-[12px] font-medium text-white/95">
                            Putar {video.label}
                        </span>
                    </button>
                )}
            </div>
            <a
                href={video.url}
                target="_blank"
                rel="noopener noreferrer"
                className={`flex items-center justify-between gap-2 border-t px-3 py-2 text-[12px] font-medium transition-colors duration-150 ${
                    tone === "dark"
                        ? "border-white/15 text-white/85 hover:text-white"
                        : "border-border-subtle bg-surface text-text-secondary hover:bg-surface-muted hover:text-navy"
                }`}
            >
                <span className="truncate">
                    Buka di {PROVIDER_LABEL[video.provider]}
                </span>
                <ExternalLink className="h-3.5 w-3.5 shrink-0" />
            </a>
        </div>
    );
}

function providerBackdrop(provider: VideoEmbed["provider"]): string {
    switch (provider) {
        case "tiktok":
            return "bg-[#0F172A]";
        case "instagram":
            return "bg-[#1A2563]";
        case "drive":
            return "bg-[#09103A]";
        default:
            return "bg-slate-900";
    }
}
