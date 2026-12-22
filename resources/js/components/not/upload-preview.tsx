import {
    Bookmark,
    ChevronLeft,
    ChevronRight,
    Globe,
    Heart,
    Image as ImageIcon,
    MessageCircle,
    MoreHorizontal,
    Music2,
    Play,
    Repeat2,
    Send,
    Share2,
    ThumbsUp,
} from "lucide-react";
import { useEffect, useState } from "react";
import type { Kind, PlatformKey } from "@/components/not/upload-shared";

/* Ikon platform sederhana untuk menandai akun. Bukan logo resmi. */
export function PlatformGlyph({ platform, className = "h-5 w-5" }: { platform: PlatformKey; className?: string }) {
    if (platform === "facebook") {
        return (
            <span className={`inline-flex shrink-0 items-center justify-center rounded-full bg-[#1877F2] text-white ${className}`} aria-hidden="true">
                <svg viewBox="0 0 24 24" className="h-[62%] w-[62%]" fill="currentColor">
                    <path d="M14.2 8.3V6.6c0-.8.2-1.3 1.4-1.3h1.6V2.4c-.3 0-1.2-.1-2.3-.1-2.3 0-3.9 1.4-3.9 4v2H8.5v3.2H11V22h3.2v-10.5h2.6l.4-3.2h-3Z" />
                </svg>
            </span>
        );
    }
    if (platform === "instagram") {
        return (
            <span
                className={`inline-flex shrink-0 items-center justify-center rounded-[30%] bg-[linear-gradient(45deg,#F58529,#DD2A7B_45%,#8134AF_75%,#515BD4)] text-white ${className}`}
                aria-hidden="true"
            >
                <svg viewBox="0 0 24 24" className="h-[64%] w-[64%]" fill="none" stroke="currentColor" strokeWidth="2.2">
                    <rect x="3.5" y="3.5" width="17" height="17" rx="5" />
                    <circle cx="12" cy="12" r="4" />
                    <circle cx="17.3" cy="6.7" r="1" fill="currentColor" stroke="none" />
                </svg>
            </span>
        );
    }
    if (platform === "threads") {
        return (
            <span className={`inline-flex shrink-0 items-center justify-center rounded-full bg-black text-white ${className}`} aria-hidden="true">
                <svg viewBox="0 0 24 24" className="h-[60%] w-[60%]" fill="none" stroke="currentColor" strokeWidth="2.3" strokeLinecap="round">
                    <path d="M16.5 11.2c-.4-2.6-2-3.9-4.3-3.9-2.6 0-4.4 2-4.4 4.8 0 2.9 1.9 4.9 4.6 4.9 2.2 0 3.6-1.2 3.6-2.9 0-1.6-1.3-2.6-3.3-2.6-1.5 0-2.4.8-2.4 1.8 0 .9.7 1.5 1.7 1.5 1.6 0 2.8-1.5 2.8-4.3 0-3.7-2.4-6-6-6" />
                    <path d="M16.6 11.6c2.3.8 3.4 2.4 3.4 4.4 0 3.2-3 5.7-7.7 5.7" />
                </svg>
            </span>
        );
    }
    return (
        <span className={`inline-flex shrink-0 items-center justify-center rounded-full bg-black text-white ${className}`} aria-hidden="true">
            <svg viewBox="0 0 24 24" className="h-[60%] w-[60%]" fill="currentColor">
                <path d="M16.6 2.5h-3.3v12.6a2.8 2.8 0 1 1-2.8-2.8c.3 0 .6 0 .8.1V9a6.2 6.2 0 1 0 5.3 6.1V8.7a7.7 7.7 0 0 0 4.4 1.4V6.8a4.4 4.4 0 0 1-4.4-4.3Z" />
            </svg>
        </span>
    );
}

export type PreviewMedia = { url: string; type: "image" | "video" };
export type PreviewSurface = "feed" | "reel" | "story" | "tiktok" | "text";

/** Avatar bulat dengan huruf awal nama akun; foto profil asli tidak disimpan di sistem. */
function Avatar({ name, platform, size = "h-8 w-8" }: { name: string; platform: PlatformKey; size?: string }) {
    const ring = platform === "instagram" ? "ring-2 ring-pink-500/80 ring-offset-1" : "";
    return (
        <span className={`inline-flex shrink-0 items-center justify-center rounded-full bg-navy text-[12px] font-semibold text-white ${size} ${ring}`}>
            {(name.trim()[0] ?? "J").toUpperCase()}
        </span>
    );
}

function MediaView({ item, fit = "cover" }: { item: PreviewMedia | undefined; fit?: "cover" | "contain" }) {
    if (!item) {
        return (
            <div className="flex h-full w-full flex-col items-center justify-center gap-1.5 bg-slate-100 text-slate-400">
                <ImageIcon className="h-7 w-7" />
                <span className="text-[11px]">Media tampil di sini</span>
            </div>
        );
    }
    const cls = `h-full w-full ${fit === "cover" ? "object-cover" : "object-contain"}`;
    return item.type === "video" ? <video src={item.url} className={cls} muted loop autoPlay playsInline /> : <img src={item.url} alt="" className={cls} />;
}

function Dots({ count, index, light = false }: { count: number; index: number; light?: boolean }) {
    if (count < 2) return null;
    return (
        <div className="flex items-center justify-center gap-1">
            {Array.from({ length: count }, (_, i) => (
                <span
                    key={i}
                    className={`h-1.5 w-1.5 rounded-full ${i === index ? (light ? "bg-white" : "bg-sky-500") : light ? "bg-white/45" : "bg-slate-300"}`}
                />
            ))}
        </div>
    );
}

function Caption({ text, max, name }: { text: string; max: number; name?: string }) {
    const [open, setOpen] = useState(false);
    if (!text.trim()) return <p className="text-[12.5px] text-slate-400 italic">Caption tampil di sini</p>;
    const long = text.length > max;
    return (
        <p className="text-[12.5px] leading-snug whitespace-pre-line text-slate-900">
            {name && <span className="mr-1 font-semibold">{name}</span>}
            {long && !open ? text.slice(0, max).trimEnd() : text}
            {long && (
                <button type="button" className="ml-1 text-slate-500" onClick={() => setOpen(!open)}>
                    {open ? "lebih sedikit" : "... selengkapnya"}
                </button>
            )}
        </p>
    );
}

function Slider({
    media,
    index,
    setIndex,
    className,
    light = false,
}: {
    media: PreviewMedia[];
    index: number;
    setIndex: (i: number) => void;
    className: string;
    light?: boolean;
}) {
    return (
        <div className={`relative overflow-hidden ${className}`}>
            <MediaView item={media[index]} />
            {media.length > 1 && (
                <>
                    <span className="absolute top-2 right-2 rounded-full bg-black/60 px-2 py-0.5 text-[10.5px] font-medium text-white">
                        {index + 1}/{media.length}
                    </span>
                    {index > 0 && (
                        <button
                            type="button"
                            aria-label="Media sebelumnya"
                            onClick={() => setIndex(index - 1)}
                            className="absolute top-1/2 left-1.5 flex h-6 w-6 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-slate-800 shadow"
                        >
                            <ChevronLeft className="h-4 w-4" />
                        </button>
                    )}
                    {index < media.length - 1 && (
                        <button
                            type="button"
                            aria-label="Media berikutnya"
                            onClick={() => setIndex(index + 1)}
                            className="absolute top-1/2 right-1.5 flex h-6 w-6 -translate-y-1/2 items-center justify-center rounded-full bg-white/90 text-slate-800 shadow"
                        >
                            <ChevronRight className="h-4 w-4" />
                        </button>
                    )}
                    {light && (
                        <div className="absolute inset-x-0 bottom-16">
                            <Dots count={media.length} index={index} light />
                        </div>
                    )}
                </>
            )}
        </div>
    );
}

function Phone({ children }: { children: React.ReactNode }) {
    return (
        <div className="relative mx-auto aspect-[9/16] w-[264px] overflow-hidden rounded-[30px] border-[7px] border-slate-900 bg-black shadow-[0_18px_40px_-18px_rgba(9,16,58,0.55)]">
            {children}
        </div>
    );
}

/** Pratinjau perkiraan satu platform. Berubah langsung saat media, caption, akun, atau jenis diubah. */
export function PostPreview({
    platform,
    surface,
    kind,
    media,
    caption,
    account,
    device,
}: {
    platform: PlatformKey;
    surface: PreviewSurface;
    kind: Kind;
    media: PreviewMedia[];
    caption: string;
    account: string;
    device: "mobile" | "desktop";
}) {
    const [index, setIndex] = useState(0);
    useEffect(() => {
        if (index > Math.max(0, media.length - 1)) setIndex(Math.max(0, media.length - 1));
    }, [media.length, index]);
    const handle = account.replace(/\s+/g, "").toLowerCase();
    const wide = device === "desktop";

    if (surface === "story") {
        return (
            <Phone>
                <MediaView item={media[0]} />
                <div className="absolute inset-x-0 top-0 bg-gradient-to-b from-black/55 to-transparent px-3 pt-2.5 pb-6">
                    <div className="h-0.5 overflow-hidden rounded-full bg-white/40">
                        <div className="h-full w-1/3 rounded-full bg-white" />
                    </div>
                    <div className="mt-2 flex items-center gap-2 text-white">
                        <Avatar name={account} platform={platform} size="h-7 w-7" />
                        <span className="text-[12px] font-semibold">{platform === "instagram" ? handle : account}</span>
                        <span className="text-[11px] text-white/70">Baru saja</span>
                        <MoreHorizontal className="ml-auto h-4 w-4" />
                    </div>
                </div>
                <div className="absolute inset-x-0 bottom-0 flex items-center gap-2 px-3 pb-3">
                    <div className="flex-1 rounded-full border border-white/60 px-3 py-1.5 text-[11px] text-white/80">Kirim pesan</div>
                    <Heart className="h-5 w-5 text-white" />
                    <Send className="h-5 w-5 text-white" />
                </div>
            </Phone>
        );
    }

    if (surface === "reel" || surface === "tiktok") {
        const tiktok = surface === "tiktok";
        const side = tiktok
            ? [
                  { icon: Heart, label: "Suka" },
                  { icon: MessageCircle, label: "Komentar" },
                  { icon: Bookmark, label: "Simpan" },
                  { icon: Share2, label: "Bagikan" },
              ]
            : [
                  { icon: Heart, label: "Suka" },
                  { icon: MessageCircle, label: "Komentar" },
                  { icon: Send, label: "Kirim" },
                  { icon: MoreHorizontal, label: "" },
              ];
        return (
            <Phone>
                {kind === "video" ? (
                    <MediaView item={media[0]} />
                ) : (
                    <Slider media={media} index={index} setIndex={setIndex} className="h-full w-full" light />
                )}
                {media[0]?.type === "video" && kind === "video" && (
                    <Play className="pointer-events-none absolute top-1/2 left-1/2 h-10 w-10 -translate-x-1/2 -translate-y-1/2 text-white/0" />
                )}
                <div className="pointer-events-none absolute top-0 inset-x-0 flex justify-center pt-3 text-[12px] font-semibold text-white drop-shadow">
                    {tiktok ? "Untuk Anda" : "Reels"}
                </div>
                <div className="pointer-events-none absolute right-2 bottom-20 flex flex-col items-center gap-3.5 text-white drop-shadow">
                    {tiktok && <Avatar name={account} platform={platform} size="h-9 w-9" />}
                    {side.map((s, i) => (
                        <span key={i} className="flex flex-col items-center gap-0.5">
                            <s.icon className="h-6 w-6" />
                            {s.label && <span className="text-[9.5px]">{s.label}</span>}
                        </span>
                    ))}
                </div>
                <div className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/75 via-black/30 to-transparent px-3 pt-10 pb-3 text-white">
                    <div className="flex items-center gap-2">
                        {!tiktok && <Avatar name={account} platform={platform} size="h-7 w-7" />}
                        <span className="text-[12.5px] font-semibold">{tiktok ? `@${handle}` : platform === "instagram" ? handle : account}</span>
                        {!tiktok && <span className="rounded-md border border-white/70 px-1.5 text-[10px]">Ikuti</span>}
                    </div>
                    <p className="mt-1 line-clamp-2 pr-10 text-[11.5px] leading-snug whitespace-pre-line text-white/95">{caption || "Caption tampil di sini"}</p>
                    <p className="mt-1.5 flex items-center gap-1 text-[10.5px] text-white/85">
                        <Music2 className="h-3 w-3" />
                        {tiktok ? "Suara asli" : "Audio asli"} · {tiktok ? handle : account}
                    </p>
                </div>
            </Phone>
        );
    }

    if (platform === "instagram") {
        return (
            <div className={`mx-auto overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm ${wide ? "w-[440px]" : "w-[330px]"}`}>
                <div className="flex items-center gap-2.5 px-3 py-2.5">
                    <Avatar name={account} platform={platform} />
                    <span className="text-[12.5px] font-semibold text-slate-900">{handle}</span>
                    <MoreHorizontal className="ml-auto h-4 w-4 text-slate-700" />
                </div>
                <Slider media={media} index={index} setIndex={setIndex} className="aspect-[4/5] w-full bg-slate-100" />
                <div className="px-3 pt-2.5 pb-3">
                    <div className="flex items-center gap-3.5 text-slate-900">
                        <Heart className="h-[22px] w-[22px]" />
                        <MessageCircle className="h-[22px] w-[22px]" />
                        <Send className="h-[22px] w-[22px]" />
                        <div className="flex-1">
                            <Dots count={media.length} index={index} />
                        </div>
                        <Bookmark className="h-[22px] w-[22px]" />
                    </div>
                    <div className="mt-2">
                        <Caption text={caption} max={125} name={handle} />
                    </div>
                </div>
            </div>
        );
    }

    if (platform === "threads") {
        return (
            <div className={`mx-auto rounded-xl border border-slate-200 bg-white p-3.5 shadow-sm ${wide ? "w-[460px]" : "w-[330px]"}`}>
                <div className="flex gap-2.5">
                    <Avatar name={account} platform={platform} size="h-9 w-9" />
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-1.5">
                            <span className="text-[13px] font-semibold text-slate-900">{handle}</span>
                            <span className="text-[12px] text-slate-400">Baru saja</span>
                            <MoreHorizontal className="ml-auto h-4 w-4 text-slate-500" />
                        </div>
                        <div className="mt-0.5">
                            <Caption text={caption} max={500} />
                        </div>
                        {media.length > 0 && (
                            <div className="no-scrollbar mt-2.5 flex gap-1.5 overflow-x-auto">
                                {media.map((m, i) => (
                                    <div key={i} className={`shrink-0 overflow-hidden rounded-lg bg-slate-100 ${media.length > 1 ? "h-44 w-32" : "aspect-[4/5] w-full"}`}>
                                        <MediaView item={m} />
                                    </div>
                                ))}
                            </div>
                        )}
                        <div className="mt-2.5 flex items-center gap-4 text-slate-700">
                            <Heart className="h-[18px] w-[18px]" />
                            <MessageCircle className="h-[18px] w-[18px]" />
                            <Repeat2 className="h-[18px] w-[18px]" />
                            <Send className="h-[18px] w-[18px]" />
                        </div>
                    </div>
                </div>
            </div>
        );
    }

    // Facebook: caption di atas media.
    return (
        <div className={`mx-auto overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm ${wide ? "w-[500px]" : "w-[330px]"}`}>
            <div className="flex items-center gap-2.5 px-3 pt-3">
                <Avatar name={account} platform={platform} size="h-9 w-9" />
                <div className="min-w-0">
                    <p className="text-[13px] font-semibold text-slate-900">{account}</p>
                    <p className="flex items-center gap-1 text-[11px] text-slate-500">
                        Baru saja · <Globe className="h-3 w-3" />
                    </p>
                </div>
                <MoreHorizontal className="ml-auto h-4 w-4 text-slate-600" />
            </div>
            <div className="px-3 pt-2 pb-2.5">
                <Caption text={caption} max={wide ? 240 : 160} />
            </div>
            {surface !== "text" &&
                (kind === "carousel" && media.length > 1 ? (
                    <div className="grid grid-cols-2 gap-0.5 bg-slate-100">
                        {media.slice(0, 4).map((m, i) => (
                            <div key={i} className="relative aspect-square overflow-hidden">
                                <MediaView item={m} />
                                {i === 3 && media.length > 4 && (
                                    <span className="absolute inset-0 flex items-center justify-center bg-black/45 text-lg font-semibold text-white">+{media.length - 4}</span>
                                )}
                            </div>
                        ))}
                    </div>
                ) : (
                    <div className="aspect-[4/5] w-full bg-slate-100">
                        <MediaView item={media[0]} />
                    </div>
                ))}
            <div className="mx-3 flex items-center justify-between border-b border-slate-200 py-1.5 text-[11px] text-slate-500">
                <span className="flex items-center gap-1">
                    <span className="inline-flex h-4 w-4 items-center justify-center rounded-full bg-[#1877F2] text-white">
                        <ThumbsUp className="h-2.5 w-2.5" />
                    </span>
                    0
                </span>
                <span>0 komentar</span>
            </div>
            <div className="grid grid-cols-3 px-2 py-1 text-[12px] font-medium text-slate-600">
                {[
                    { icon: ThumbsUp, t: "Suka" },
                    { icon: MessageCircle, t: "Komentari" },
                    { icon: Share2, t: "Bagikan" },
                ].map((a) => (
                    <span key={a.t} className="flex items-center justify-center gap-1.5 py-1.5">
                        <a.icon className="h-4 w-4" />
                        {a.t}
                    </span>
                ))}
            </div>
        </div>
    );
}
