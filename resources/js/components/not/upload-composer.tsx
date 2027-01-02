import { router } from "@inertiajs/react";
import {
    AlertTriangle,
    Aperture,
    AtSign,
    CalendarDays,
    Check,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Clapperboard,
    Clock3,
    Copy,
    Eraser,
    GalleryHorizontal,
    GripVertical,
    Hash,
    Image as ImageIcon,
    ImagePlus,
    Inbox,
    Info,
    Link2,
    Loader2,
    Monitor,
    Play,
    Replace,
    RotateCcw,
    Save,
    Send,
    Smartphone,
    Smile,
    Trash2,
    UploadCloud,
    WandSparkles,
    WrapText,
    X,
    Images,
} from "lucide-react";
import {
    useCallback,
    useEffect,
    useMemo,
    useRef,
    useState,
} from "react";
import { readXsrf } from "@/components/agents/agent-shell";
import { LibraryPicker, type LibraryPicked } from "@/components/not/upload-library";
import { PlatformGlyph, PostPreview, type PreviewSurface } from "@/components/not/upload-preview";
import {
    CHUNK,
    IMAGE_EXT,
    PRIVACY_LABEL,
    VIDEO_EXT,
    extOf,
    fmtDuration,
    fmtMb,
    problemsFor,
    randomId,
    readImageMeta,
    readVideoMeta,
    type Kind,
    type MediaEntry,
    type PlatformKey,
    type Problem,
    type Props,
} from "@/components/not/upload-shared";
import { btn } from "@/components/ui";
import { useModalBehavior } from "@/hooks/use-modal-behavior";

type CType = "post" | "carousel" | "reel" | "story";
type Mode = "now" | "schedule" | "draft";
type Zone = "WIB" | "WITA" | "WIT";
type When = { date: string; hour: string; minute: string };
type CMedia = Omit<MediaEntry, "file"> & { file: File | null };
type TikTokSettings = {
    privacy_level: string;
    allow_comment: boolean;
    allow_duet: boolean;
    allow_stitch: boolean;
    brand_organic: boolean;
    brand_content: boolean;
    consent: boolean;
};

const TYPES: { key: CType; label: string; icon: typeof ImageIcon; hint: string }[] = [
    { key: "post", label: "Postingan", icon: ImageIcon, hint: "Satu foto. Tanpa media menjadi postingan teks untuk Facebook dan Threads." },
    { key: "carousel", label: "Carousel", icon: GalleryHorizontal, hint: "2 sampai 10 foto atau video yang digeser dalam satu postingan." },
    { key: "reel", label: "Reel", icon: Clapperboard, hint: "Satu video tegak 9:16. Di TikTok tampil sebagai video, di Threads sebagai postingan video." },
    { key: "story", label: "Story", icon: Aperture, hint: "Satu foto atau video tegak, tampil 24 jam di Facebook dan Instagram." },
];

const ORDER: PlatformKey[] = ["facebook", "instagram", "threads", "tiktok"];
const META_KEYS: PlatformKey[] = ["facebook", "instagram", "threads"];

const ZONES: { key: Zone; label: string; offset: number; tz: string }[] = [
    { key: "WIB", label: "WIB, Asia/Jakarta, UTC+7", offset: 7, tz: "Asia/Jakarta" },
    { key: "WITA", label: "WITA, Asia/Makassar, UTC+8", offset: 8, tz: "Asia/Makassar" },
    { key: "WIT", label: "WIT, Asia/Jayapura, UTC+9", offset: 9, tz: "Asia/Jayapura" },
];

const EMOJI = ["😊", "😍", "🔥", "✨", "💯", "🙌", "👍", "👉", "👇", "✅", "💧", "🧴", "🧼", "🌿", "💪", "😎", "🤩", "🥰", "🎉", "🎁", "📦", "🚚", "⏰", "📌", "💬", "❤️", "💙", "⭐", "🛒", "🏷️"];

const STORAGE_KEY = "junso-upload-composer-v1";
const HOURS = Array.from({ length: 24 }, (_, i) => String(i).padStart(2, "0"));
const MINUTES = Array.from({ length: 12 }, (_, i) => String(i * 5).padStart(2, "0"));

const pad = (n: number) => String(n).padStart(2, "0");

/** Waktu sekarang ditambah beberapa menit, dibulatkan ke 5 menit berikutnya, dalam zona yang dipilih. */
/** Jam awal untuk tanggal dari kalender: jam yang diklik, atau 19.00. Untuk hari ini yang sudah lewat jamnya, satu jam dari sekarang. */
function whenForDate(p: { date: string; hour: string | null }): When {
    const wanted: When = { date: p.date, hour: p.hour ?? "19", minute: "00" };
    const soon = whenFromNow(60, 7);
    return `${wanted.date} ${wanted.hour}:00` < `${soon.date} ${soon.hour}:${soon.minute}` && wanted.date === soon.date ? soon : wanted;
}

function whenFromNow(minutes: number, offset: number): When {
    const t = new Date(Date.now() + minutes * 60_000 + offset * 3_600_000);
    let m = Math.ceil(t.getUTCMinutes() / 5) * 5;
    if (m === 60) {
        t.setUTCHours(t.getUTCHours() + 1);
        m = 0;
    }
    return { date: `${t.getUTCFullYear()}-${pad(t.getUTCMonth() + 1)}-${pad(t.getUTCDate())}`, hour: pad(t.getUTCHours()), minute: pad(m) };
}

function instantOf(w: When, offset: number): Date | null {
    const [y, mo, d] = w.date.split("-").map(Number);
    if (!y || !mo || !d) return null;
    return new Date(Date.UTC(y, mo - 1, d, Number(w.hour) - offset, Number(w.minute)));
}

/** Jam dari isian tersimpan yang sudah lewat diganti satu jam dari sekarang, supaya tidak langsung ditolak. */
function notPast(w: When | undefined, offset: number): When | undefined {
    if (!w) return w;
    const inst = instantOf(w, offset);
    return inst && inst.getTime() >= Date.now() + 5 * 60_000 ? w : whenFromNow(60, offset);
}

/** Format yang dikirim ke server: Y-m-d H:i dalam WIB. */
function wibString(instant: Date): string {
    const t = new Date(instant.getTime() + 7 * 3_600_000);
    return `${t.getUTCFullYear()}-${pad(t.getUTCMonth() + 1)}-${pad(t.getUTCDate())} ${pad(t.getUTCHours())}:${pad(t.getUTCMinutes())}`;
}

function longDate(instant: Date, zone: (typeof ZONES)[number]): string {
    const day = new Intl.DateTimeFormat("id-ID", { timeZone: zone.tz, weekday: "long", day: "numeric", month: "long", year: "numeric" }).format(instant);
    const time = new Intl.DateTimeFormat("id-ID", { timeZone: zone.tz, hour: "2-digit", minute: "2-digit", hour12: false }).format(instant).replace(":", ".");
    return `${day} pukul ${time} ${zone.key}`;
}

function ratioLabel(w: number | null, h: number | null): string {
    if (!w || !h) return "";
    const r = w / h;
    const known: [number, string][] = [
        [9 / 16, "9:16"],
        [4 / 5, "4:5"],
        [1, "1:1"],
        [16 / 9, "16:9"],
        [3 / 4, "3:4"],
        [4 / 3, "4:3"],
        [1.91, "1,91:1"],
    ];
    const hit = known.find(([v]) => Math.abs(v - r) < 0.03);
    return hit ? hit[1] : `${r.toLocaleString("id-ID", { maximumFractionDigits: 2 })}:1`;
}

function kindOf(type: CType, media: CMedia[]): { kind: Kind; error: string | null } {
    const videos = media.filter((m) => m.type === "video").length;
    const n = media.length;
    if (type === "post") {
        if (n === 0) return { kind: "teks", error: null };
        if (videos > 0) return { kind: "foto", error: "Video diunggah sebagai Reel atau Story." };
        return { kind: "foto", error: n > 1 ? "Lebih dari satu foto diunggah sebagai Carousel." : null };
    }
    if (type === "carousel") return { kind: videos > 0 ? "campuran" : "carousel", error: n < 2 ? "Carousel butuh 2 sampai 10 foto atau video." : null };
    if (type === "reel") return { kind: "video", error: n === 1 && videos === 1 ? null : n === 0 ? "Unggah satu video." : "Reel butuh satu video." };
    return { kind: media[0]?.type === "video" ? "video" : "foto", error: n === 1 ? null : "Unggah satu foto atau video." };
}

function formatOf(type: CType, kind: Kind, p: PlatformKey, tiktokFormat: string, allowed: string[]): string | null {
    let f: string | null;
    if (p === "tiktok") f = type === "story" ? null : tiktokFormat;
    else if (type === "story") f = p === "threads" ? null : "story";
    else if (type === "reel") f = p === "threads" ? "feed" : "reels";
    else f = "feed";
    return f !== null && allowed.includes(f) ? f : null;
}

function surfaceOf(type: CType, kind: Kind, p: PlatformKey): PreviewSurface {
    if (p === "tiktok") return "tiktok";
    if (type === "story") return "story";
    if (type === "reel") return p === "threads" ? "feed" : "reel";
    if (kind === "teks") return "text";
    return "feed";
}

function unavailableReason(type: CType, kind: Kind, p: PlatformKey): string {
    if (type === "story") return "Story hanya untuk Facebook dan Instagram.";
    if (kind === "teks") return "Butuh foto atau video.";
    if (kind === "campuran") return "Carousel dengan video hanya untuk Instagram dan Threads.";
    return "Tidak menerima jenis ini.";
}

type Saved = {
    type: CType;
    selected: PlatformKey[];
    tiktokFormat: "langsung" | "draf";
    title: string;
    caption: string;
    custom: boolean;
    captions: Partial<Record<PlatformKey, string>>;
    comment: string;
    mode: Mode;
    zone: Zone;
    when: When;
    perPlatform: boolean;
    times: Partial<Record<PlatformKey, When>>;
    media: Omit<CMedia, "file" | "preview">[];
};

function loadSaved(): Saved | null {
    try {
        const raw = window.localStorage.getItem(STORAGE_KEY);
        return raw ? (JSON.parse(raw) as Saved) : null;
    } catch {
        return null;
    }
}

/* ------------------------------------------------------------------ */
/* Kotak caption dengan alat bantu                                    */
/* ------------------------------------------------------------------ */

function CaptionEditor({
    id,
    value,
    onChange,
    limit,
    limitLabel,
    hashtags,
}: {
    id: string;
    value: string;
    onChange: (v: string) => void;
    limit: number;
    limitLabel: string;
    hashtags: string[];
}) {
    const ref = useRef<HTMLTextAreaElement>(null);
    const [pop, setPop] = useState<"emoji" | "hashtag" | null>(null);
    const [copied, setCopied] = useState(false);
    const over = value.length > limit;

    useEffect(() => {
        if (!pop) return;
        const close = (e: KeyboardEvent) => e.key === "Escape" && setPop(null);
        window.addEventListener("keydown", close);
        return () => window.removeEventListener("keydown", close);
    }, [pop]);

    const insert = (text: string) => {
        const el = ref.current;
        const start = el?.selectionStart ?? value.length;
        const end = el?.selectionEnd ?? value.length;
        const next = value.slice(0, start) + text + value.slice(end);
        onChange(next);
        setPop(null);
        requestAnimationFrame(() => {
            if (!el) return;
            el.focus();
            el.selectionStart = el.selectionEnd = start + text.length;
        });
    };

    const tool = "inline-flex h-8 w-8 items-center justify-center rounded-lg text-text-muted transition hover:bg-surface-muted hover:text-text-primary focus-visible:ring-2 focus-visible:ring-navy/30 focus-visible:outline-none";

    return (
        <div className={`rounded-lg border bg-surface transition focus-within:ring-2 ${over ? "border-red-300 focus-within:ring-red-100" : "border-border-subtle focus-within:border-navy/40 focus-within:ring-navy/10"}`}>
            <textarea
                id={id}
                ref={ref}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder="Tulis caption di sini..."
                className="block min-h-[180px] w-full resize-y rounded-t-lg bg-transparent px-3.5 py-3 text-[14px] leading-relaxed text-text-primary outline-none placeholder:text-text-muted/70"
            />
            <div className="relative flex flex-wrap items-center gap-0.5 border-t border-border-subtle px-1.5 py-1">
                <button type="button" className={tool} title="Emoji" aria-label="Sisipkan emoji" onClick={() => setPop(pop === "emoji" ? null : "emoji")}>
                    <Smile className="h-[18px] w-[18px]" />
                </button>
                <button type="button" className={tool} title="Hashtag" aria-label="Sisipkan hashtag" onClick={() => setPop(pop === "hashtag" ? null : "hashtag")}>
                    <Hash className="h-[18px] w-[18px]" />
                </button>
                <button type="button" className={tool} title="Sebut akun" aria-label="Sebut akun" onClick={() => insert("@")}>
                    <AtSign className="h-[18px] w-[18px]" />
                </button>
                <button type="button" className={tool} title="Baris baru" aria-label="Sisipkan baris baru" onClick={() => insert("\n")}>
                    <WrapText className="h-[18px] w-[18px]" />
                </button>
                <span className="mx-1 h-5 w-px bg-border-subtle" />
                <button
                    type="button"
                    className={tool}
                    title={copied ? "Tersalin" : "Salin caption"}
                    aria-label="Salin caption"
                    disabled={!value}
                    onClick={() => {
                        void navigator.clipboard?.writeText(value).then(() => {
                            setCopied(true);
                            window.setTimeout(() => setCopied(false), 1500);
                        });
                    }}
                >
                    {copied ? <Check className="h-[18px] w-[18px] text-emerald-600" /> : <Copy className="h-[18px] w-[18px]" />}
                </button>
                <button type="button" className={tool} title="Kosongkan" aria-label="Kosongkan caption" disabled={!value} onClick={() => onChange("")}>
                    <Eraser className="h-[18px] w-[18px]" />
                </button>
                <span className={`ml-auto pr-1.5 text-[12px] tabular-nums ${over ? "font-semibold text-red-600" : "text-text-muted"}`} title={limitLabel}>
                    {value.length.toLocaleString("id-ID")} / {limit.toLocaleString("id-ID")}
                </span>

                {pop === "emoji" && (
                    <div className="absolute inset-x-1 bottom-full z-20 mb-1.5 grid max-w-[272px] grid-cols-8 gap-0.5 rounded-xl border border-border-subtle bg-surface p-2 shadow-lg sm:inset-x-auto sm:left-1 sm:w-[272px]">
                        {EMOJI.map((e) => (
                            <button key={e} type="button" data-compact="1" className="h-8 min-w-0 rounded-md text-[18px] hover:bg-surface-muted" onClick={() => insert(e)}>
                                {e}
                            </button>
                        ))}
                    </div>
                )}
                {pop === "hashtag" && (
                    <div className="absolute inset-x-1 bottom-full z-20 mb-1.5 max-w-[260px] rounded-xl border border-border-subtle bg-surface p-2 shadow-lg sm:inset-x-auto sm:left-9 sm:w-[260px]">
                        <p className="px-1 pb-1.5 text-[11.5px] font-medium text-text-muted">Hashtag Junso</p>
                        <div className="flex flex-wrap gap-1">
                            {hashtags.map((h) => (
                                <button key={h} type="button" data-compact="1" className="rounded-full bg-surface-muted px-2.5 py-1 text-[12px] text-text-primary hover:bg-[#E9EDF7]" onClick={() => insert(`${h} `)}>
                                    {h}
                                </button>
                            ))}
                        </div>
                        <button type="button" data-compact="1" className="mt-2 w-full rounded-lg px-2 py-1.5 text-left text-[12px] text-navy hover:bg-surface-muted" onClick={() => insert("#")}>
                            Ketik hashtag sendiri
                        </button>
                    </div>
                )}
            </div>
            {over && <p className="px-3.5 pb-2 text-[12px] text-red-600">Melebihi batas {limitLabel}. Pendekkan caption.</p>}
        </div>
    );
}

function Card({ title, hint, action, children }: { title: string; hint?: string; action?: React.ReactNode; children: React.ReactNode }) {
    return (
        <section className="rounded-xl border border-slate-200/90 bg-surface p-4 sm:p-5">
            <div className="mb-3.5 flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <h3 className="text-[14.5px] font-semibold tracking-tight text-text-primary">{title}</h3>
                    {hint && <p className="mt-0.5 text-[12.5px] leading-snug text-text-muted">{hint}</p>}
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

function Switch({ on, onChange, label }: { on: boolean; onChange: (v: boolean) => void; label: string }) {
    return (
        <button type="button" role="switch" aria-checked={on} onClick={() => onChange(!on)} className="inline-flex items-center gap-2.5 text-[13.5px] text-text-primary">
            <span className={`relative h-5 w-9 shrink-0 rounded-full transition ${on ? "bg-navy" : "bg-slate-300"}`}>
                <span className={`absolute top-0.5 h-4 w-4 rounded-full bg-white shadow transition-all ${on ? "left-[18px]" : "left-0.5"}`} />
            </span>
            {label}
        </button>
    );
}

const fieldCls =
    "h-10 w-full rounded-lg border border-border-subtle bg-surface px-3 text-[14px] text-text-primary outline-none transition focus:border-navy/40 focus:ring-2 focus:ring-navy/10 disabled:bg-surface-muted";

/* ------------------------------------------------------------------ */
/* Form Buat konten                                                   */
/* ------------------------------------------------------------------ */

/** Tanggal dan jam dari kalender. key berubah setiap kali tanggal diklik agar form ikut berganti walau tanggalnya sama. */
export type ComposerPrefill = { date: string; hour: string | null; key: number };

export function UploadComposer({
    data,
    onDone,
    prefill = null,
    incoming = null,
}: {
    data: Props;
    onDone: () => void;
    prefill?: ComposerPrefill | null;
    incoming?: { items: LibraryPicked[]; key: number } | null;
}) {
    const { rules, platforms, connections, tiktokDraft, quotas, hashtags, connectLinks, publishHere } = data;
    // Karyawan tanpa izin menyetujui hanya mengusulkan tanggal dan jam. Kontennya masuk draf sampai disetujui.
    const approver = data.canEdit;
    const saved = useMemo(() => (typeof window === "undefined" ? null : loadSaved()), []);
    const labelOf = useCallback((k: PlatformKey) => platforms.find((p) => p.key === k)?.label ?? k, [platforms]);
    const limitOf = useCallback((k: PlatformKey) => platforms.find((p) => p.key === k)?.caption_max ?? 2200, [platforms]);
    const accountOf = (k: PlatformKey) => connections[k]?.account ?? "Junso";

    const [type, setType] = useState<CType>(saved?.type ?? "post");
    const [selected, setSelected] = useState<PlatformKey[]>(saved?.selected ?? ORDER.filter((k) => connections[k]?.ready && k !== "threads"));
    const [tiktokFormat, setTiktokFormat] = useState<"langsung" | "draf">(saved?.tiktokFormat ?? "langsung");
    const [media, setMedia] = useState<CMedia[]>(
        () =>
            saved?.media
                ?.filter((m) => m.path)
                .map((m) => ({ ...m, file: null, state: "done" as const, progress: 100, error: null, preview: `/agen/upload/temp?path=${encodeURIComponent(m.path ?? "")}` })) ?? [],
    );
    const [title, setTitle] = useState(saved?.title ?? "");
    const [caption, setCaption] = useState(saved?.caption ?? "");
    const [custom, setCustom] = useState(saved?.custom ?? false);
    const [captions, setCaptions] = useState<Partial<Record<PlatformKey, string>>>(saved?.captions ?? {});
    const [capTab, setCapTab] = useState<PlatformKey | null>(null);
    const [comment, setComment] = useState(saved?.comment ?? "");
    const [mode, setMode] = useState<Mode>(!approver ? "schedule" : prefill ? "schedule" : (saved?.mode ?? "now"));
    const [zone, setZone] = useState<Zone>(saved?.zone ?? "WIB");
    const zoneInfo = ZONES.find((z) => z.key === zone) ?? ZONES[0];
    const [when, setWhen] = useState<When>(() => (prefill ? whenForDate(prefill) : (notPast(saved?.when, zoneInfo.offset) ?? whenFromNow(60, zoneInfo.offset))));
    const [perPlatform, setPerPlatform] = useState(saved?.perPlatform ?? false);
    const [times, setTimes] = useState<Partial<Record<PlatformKey, When>>>(() =>
        Object.fromEntries(Object.entries(saved?.times ?? {}).map(([k, w]) => [k, notPast(w, zoneInfo.offset)])) as Partial<Record<PlatformKey, When>>,
    );
    const [tiktok, setTiktok] = useState<TikTokSettings>({ privacy_level: "", allow_comment: true, allow_duet: false, allow_stitch: false, brand_organic: false, brand_content: false, consent: false });
    const [privacyOptions, setPrivacyOptions] = useState<string[] | null>(null);
    const [tiktokMax, setTiktokMax] = useState<number | null>(null);
    const [tiktokError, setTiktokError] = useState("");
    const [accountsOpen, setAccountsOpen] = useState(false);
    const [previewTab, setPreviewTab] = useState<PlatformKey | null>(null);
    const [device, setDevice] = useState<"mobile" | "desktop">("mobile");
    const [mobileView, setMobileView] = useState<"edit" | "preview">("edit");
    const [dragging, setDragging] = useState(false);
    const [dragId, setDragId] = useState<string | null>(null);
    const [aiBusy, setAiBusy] = useState(false);
    const [aiNote, setAiNote] = useState<{ tone: "ok" | "warn"; text: string } | null>(null);
    const [suggesting, setSuggesting] = useState(false);
    const [confirm, setConfirm] = useState<Mode | null>(null);
    const closeConfirm = useCallback(() => setConfirm(null), []);
    useModalBehavior(confirm !== null, closeConfirm);
    const [submitting, setSubmitting] = useState(false);
    const [serverErrors, setServerErrors] = useState<string[]>([]);
    const [issuesOpen, setIssuesOpen] = useState(false);
    const [now, setNow] = useState(() => Date.now());
    const inputRef = useRef<HTMLInputElement>(null);
    const replaceRef = useRef<HTMLInputElement>(null);
    const replaceId = useRef<string | null>(null);
    const accountsRef = useRef<HTMLDivElement>(null);
    const mediaRef = useRef<CMedia[]>(media);
    mediaRef.current = media;

    useEffect(() => {
        const t = window.setInterval(() => setNow(Date.now()), 30_000);
        return () => window.clearInterval(t);
    }, []);
    useEffect(() => () => mediaRef.current.forEach((m) => m.file && URL.revokeObjectURL(m.preview)), []);

    const { kind, error: kindError } = kindOf(type, media);
    const allowedFor = useCallback((k: PlatformKey, kd: Kind) => rules.formats[kd]?.[k] ?? [], [rules]);
    const formatFor = useCallback((k: PlatformKey) => formatOf(type, kind, k, tiktokFormat, allowedFor(k, kind)), [type, kind, tiktokFormat, allowedFor]);
    const ordered = ORDER.filter((k) => selected.includes(k));
    const typeLabel = TYPES.find((t) => t.key === type)?.label ?? "";

    // Simpan isi form di perangkat ini, agar tidak hilang saat halaman dimuat ulang.
    useEffect(() => {
        const t = window.setTimeout(() => {
            const payload: Saved = {
                type,
                selected,
                tiktokFormat,
                title,
                caption,
                custom,
                captions,
                comment,
                mode,
                zone,
                when,
                perPlatform,
                times,
                media: media.filter((m) => m.state === "done" && m.path).map(({ file: _f, preview: _p, ...rest }) => rest),
            };
            try {
                window.localStorage.setItem(STORAGE_KEY, JSON.stringify(payload));
            } catch {
                // Penyimpanan perangkat penuh atau tidak tersedia: form tetap bisa dipakai.
            }
        }, 400);
        return () => window.clearTimeout(t);
    }, [type, selected, tiktokFormat, title, caption, custom, captions, comment, mode, zone, when, perPlatform, times, media]);

    const uploading = media.some((m) => m.state === "uploading");
    // Peringatan saat meninggalkan halaman ketika file masih diunggah; isi lain tersimpan di perangkat.
    useEffect(() => {
        if (!uploading) return;
        const onUnload = (e: BeforeUnloadEvent) => {
            e.preventDefault();
            e.returnValue = "";
        };
        window.addEventListener("beforeunload", onUnload);
        const off = router.on("before", (event) => {
            const visit = event.detail.visit;
            if (visit.method !== "get" || (visit.only && visit.only.length > 0)) return;
            if (visit.url.pathname === "/tasks" && visit.url.searchParams.get("mode") === "upload") return;
            if (!window.confirm("File masih diunggah dan akan hilang bila pindah halaman. Tetap pindah?")) return false;
        });
        return () => {
            window.removeEventListener("beforeunload", onUnload);
            off();
        };
    }, [uploading]);

    useEffect(() => {
        if (!accountsOpen) return;
        const onDown = (e: MouseEvent) => {
            if (accountsRef.current && !accountsRef.current.contains(e.target as Node)) setAccountsOpen(false);
        };
        const onKey = (e: KeyboardEvent) => e.key === "Escape" && setAccountsOpen(false);
        window.addEventListener("mousedown", onDown);
        window.addEventListener("keydown", onKey);
        return () => {
            window.removeEventListener("mousedown", onDown);
            window.removeEventListener("keydown", onKey);
        };
    }, [accountsOpen]);

    // Batas durasi video akun TikTok dibaca dari TikTok saat video ke TikTok dipilih.
    useEffect(() => {
        if (tiktokMax !== null || !selected.includes("tiktok") || !connections.tiktok.ready || !media.some((m) => m.type === "video")) return;
        fetch("/agen/jadwal/tiktok-creator", { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } })
            .then((r) => (r.ok ? r.json() : null))
            .then((d: { creator?: { max_video_post_duration_sec?: number } } | null) => {
                const max = d?.creator?.max_video_post_duration_sec ?? 0;
                setTiktokMax(max > 0 ? max : 600);
            })
            .catch(() => setTiktokMax(600));
    }, [selected, media, connections.tiktok.ready, tiktokMax]);

    const tiktokDirect = selected.includes("tiktok") && formatFor("tiktok") === "langsung";
    const loadPrivacy = useCallback(async () => {
        setTiktokError("");
        try {
            const res = await fetch("/agen/jadwal/tiktok-creator", { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } });
            const d = (await res.json().catch(() => ({}))) as { message?: string; creator?: { privacy_level_options?: string[] } };
            if (!res.ok || !d.creator) {
                setTiktokError(d.message ?? "Pilihan privasi TikTok tidak bisa dibaca. Pastikan akun TikTok tersambung.");
                return;
            }
            setPrivacyOptions(
                Array.isArray(d.creator.privacy_level_options)
                    ? d.creator.privacy_level_options
                    : [],
            );
        } catch {
            setTiktokError("Tidak dapat terhubung ke server saat memuat pengaturan privasi TikTok.");
        }
    }, []);
    // Tanggal yang diklik di kalender mengisi jadwal tayang, dalam WIB.
    const prefillKey = prefill?.key;
    useEffect(() => {
        if (!prefill) return;
        setMode("schedule");
        setZone("WIB");
        setPerPlatform(false);
        setWhen(whenForDate(prefill));
    }, [prefillKey]);

    useEffect(() => {
        if (approver && tiktokDirect && mode !== "draft" && privacyOptions === null && connections.tiktok.ready) void loadPrivacy();
    }, [approver, tiktokDirect, mode, privacyOptions, connections.tiktok.ready, loadPrivacy]);

    /* -------------------------- Media -------------------------- */

    const patch = (id: string, change: Partial<CMedia>) => setMedia((prev) => prev.map((m) => (m.id === id ? { ...m, ...change } : m)));

    const upload = async (entry: CMedia) => {
        if (!entry.file) return;
        const file = entry.file;
        const uploadId = randomId();
        const total = Math.max(1, Math.ceil(entry.size / CHUNK));
        patch(entry.id, { state: "uploading", progress: 0, error: null });
        try {
            for (let i = 0; i < total; i++) {
                const body = new FormData();
                body.append("upload_id", uploadId);
                body.append("index", String(i));
                body.append("total", String(total));
                body.append("name", entry.name);
                body.append("size", String(entry.size));
                body.append("chunk", file.slice(i * CHUNK, Math.min(entry.size, (i + 1) * CHUNK)), "chunk");
                const res = await fetch("/agen/upload/chunk", {
                    method: "POST",
                    body,
                    credentials: "same-origin",
                    headers: { Accept: "application/json", "X-XSRF-TOKEN": readXsrf(), "X-Requested-With": "XMLHttpRequest" },
                });
                const d = (await res.json().catch(() => ({}))) as { done?: boolean; path?: string; message?: string };
                if (!res.ok) throw new Error(d.message ?? `Unggah gagal, kode ${res.status}.`);
                patch(entry.id, { progress: Math.round(((i + 1) / total) * 100) });
                if (d.done && d.path) patch(entry.id, { state: "done", path: d.path, progress: 100 });
            }
        } catch (e) {
            patch(entry.id, { state: "error", error: e instanceof Error ? e.message : "Unggah gagal." });
        }
    };

    const acceptFor = (t: CType) => {
        const img = IMAGE_EXT.map((e) => `.${e}`).join(",");
        const vid = VIDEO_EXT.map((e) => `.${e}`).join(",");
        return t === "reel" ? vid : t === "post" ? img : `${img},${vid}`;
    };

    const makeEntry = async (file: File): Promise<CMedia | string> => {
        const ext = extOf(file.name);
        const isVideo = VIDEO_EXT.includes(ext);
        const isImage = IMAGE_EXT.includes(ext);
        if (!isVideo && !isImage) return `${file.name}: format tidak didukung. Pakai JPG, PNG, WebP, MP4, MOV, atau WebM.`;
        if (type === "reel" && !isVideo) return `${file.name}: Reel butuh video.`;
        if (type === "post" && !isImage) return `${file.name}: video diunggah sebagai Reel atau Story.`;
        const maxMb = isVideo ? rules.video_max_mb : rules.image_max_mb;
        if (file.size > maxMb * 1048576) return `${file.name}: ${fmtMb(file.size)}, maksimal ${maxMb} MB.`;
        const meta = isVideo ? await readVideoMeta(file) : { ...(await readImageMeta(file)), duration: null };
        return {
            id: randomId(),
            file,
            name: file.name,
            type: isVideo ? "video" : "image",
            size: file.size,
            preview: URL.createObjectURL(file),
            duration: meta.duration,
            width: meta.width,
            height: meta.height,
            progress: 0,
            state: "uploading",
            path: null,
            error: null,
        };
    };

    const [fileErrors, setFileErrors] = useState<string[]>([]);
    const [libraryOpen, setLibraryOpen] = useState(false);

    /** Media dari Media Library sudah tersalin di server, jadi langsung siap tanpa unggah ulang. */
    const addLibrary = (items: LibraryPicked[], errors: string[] = []) => {
        const single = type !== "carousel";
        const entries: CMedia[] = items.map((it) => ({
            id: Math.random().toString(36).slice(2),
            file: null,
            name: it.name,
            type: it.type,
            size: it.size,
            preview: `/agen/upload/temp?path=${encodeURIComponent(it.path)}`,
            duration: it.duration,
            width: it.width,
            height: it.height,
            progress: 100,
            state: "done",
            path: it.path,
            error: null,
        }));
        const out = [...errors];
        if (single) {
            if (entries.length > 1) out.push(`Jenis ${TYPES.find((t) => t.key === type)?.label ?? ""} hanya memakai satu media. Yang dipakai media pertama.`);
            if (entries.length) {
                media.forEach((m) => m.file && URL.revokeObjectURL(m.preview));
                setMedia(entries.slice(0, 1));
            }
        } else {
            setMedia((prev) => [...prev, ...entries].slice(0, rules.carousel_max));
        }
        setFileErrors(out);
    };
    const incomingKey = incoming?.key;
    useEffect(() => {
        if (incoming?.items.length) addLibrary(incoming.items);
    }, [incomingKey]);

    const addFiles = async (list: FileList | File[]) => {
        const files = Array.from(list);
        const single = type !== "carousel";
        const room = single ? 1 : rules.carousel_max - media.length;
        const errors: string[] = [];
        const added: CMedia[] = [];
        for (const file of files) {
            if (added.length >= Math.max(single ? 1 : 0, room)) {
                errors.push(`${file.name}: melebihi ${rules.carousel_max} media.`);
                continue;
            }
            const entry = await makeEntry(file);
            if (typeof entry === "string") errors.push(entry);
            else added.push(entry);
        }
        setFileErrors(errors);
        if (added.length === 0) return;
        if (single) {
            media.forEach((m) => m.file && URL.revokeObjectURL(m.preview));
            setMedia(added.slice(0, 1));
        } else {
            setMedia((prev) => [...prev, ...added]);
        }
        added.forEach((e) => void upload(e));
    };

    const replaceFile = async (id: string, file: File) => {
        const entry = await makeEntry(file);
        if (typeof entry === "string") {
            setFileErrors([entry]);
            return;
        }
        setMedia((prev) =>
            prev.map((m) => {
                if (m.id !== id) return m;
                if (m.file) URL.revokeObjectURL(m.preview);
                return entry;
            }),
        );
        void upload(entry);
    };

    const removeMedia = (id: string) =>
        setMedia((prev) => {
            const gone = prev.find((m) => m.id === id);
            if (gone?.file) URL.revokeObjectURL(gone.preview);
            return prev.filter((m) => m.id !== id);
        });

    const move = (id: string, to: number) =>
        setMedia((prev) => {
            const from = prev.findIndex((m) => m.id === id);
            if (from < 0 || to < 0 || to >= prev.length || from === to) return prev;
            const next = [...prev];
            const [item] = next.splice(from, 1);
            next.splice(to, 0, item);
            return next;
        });

    const changeType = (next: CType) => {
        setType(next);
        if (next === "story") setSelected((prev) => prev.filter((k) => k === "facebook" || k === "instagram"));
        if (next !== "carousel" && media.length > 1) setMedia((prev) => prev.slice(0, 1));
        if (next === "reel") setMedia((prev) => prev.filter((m) => m.type === "video"));
        if (next === "post") setMedia((prev) => prev.filter((m) => m.type === "image"));
        setFileErrors([]);
    };

    /* -------------------------- Caption -------------------------- */

    const captionFor = (k: PlatformKey) => (custom ? (captions[k] ?? caption) : caption);
    const activeCapTab = capTab && ordered.includes(capTab) ? capTab : ordered[0] ?? null;
    const sharedLimit = ordered.length ? Math.min(...ordered.map(limitOf)) : 2200;
    const sharedLimitOwner = ordered.find((k) => limitOf(k) === sharedLimit);

    const enableCustom = (on: boolean) => {
        if (on) {
            setCaptions((prev) => {
                const next = { ...prev };
                ordered.forEach((k) => {
                    if (next[k] === undefined) next[k] = caption;
                });
                return next;
            });
        }
        setCustom(on);
    };

    const writeWithAi = async () => {
        if (!ordered.length) {
            setAiNote({ tone: "warn", text: "Pilih akun tujuan dulu." });
            return;
        }
        setAiBusy(true);
        setAiNote(null);
        try {
            const res = await fetch("/agen/upload/ai-caption", {
                method: "POST",
                credentials: "same-origin",
                headers: { "Content-Type": "application/json", Accept: "application/json", "X-XSRF-TOKEN": readXsrf(), "X-Requested-With": "XMLHttpRequest" },
                body: JSON.stringify({
                    title,
                    notes: custom && activeCapTab ? captionFor(activeCapTab) : caption,
                    type,
                    platforms: ordered,
                    images: media.filter((m) => m.type === "image" && m.path).map((m) => m.path),
                }),
            });
            const d = (await res.json().catch(() => ({}))) as { captions?: Partial<Record<PlatformKey, string>>; ai?: boolean; message?: string };
            if (!res.ok || !d.captions) throw new Error(d.message ?? "AI belum bisa menulis caption.");
            if (ordered.length === 1) {
                setCaption(d.captions[ordered[0]] ?? caption);
            } else {
                setCaptions((prev) => ({ ...prev, ...d.captions }));
                setCustom(true);
            }
            setAiNote(
                d.ai
                    ? { tone: "ok", text: "Draf caption dari AI sudah masuk tiap platform. Periksa dan ubah bila perlu sebelum posting." }
                    : { tone: "warn", text: "AI belum aktif, caption diisi templat. Periksa sebelum posting." },
            );
        } catch (e) {
            setAiNote({ tone: "warn", text: e instanceof Error ? e.message : "AI belum bisa menulis caption." });
        } finally {
            setAiBusy(false);
        }
    };

    const commentTargets = ordered.filter((k) => (k === "instagram" || k === "facebook") && ["feed", "reels"].includes(formatFor(k) ?? ""));

    /* -------------------------- Jadwal -------------------------- */

    const whenFor = (k: PlatformKey): When => (perPlatform ? (times[k] ?? when) : when);
    const minInstant = now + 5 * 60_000;
    const scheduleErrors = useMemo(() => {
        if (mode !== "schedule") return [] as string[];
        const out: string[] = [];
        (perPlatform ? ordered : ordered.slice(0, 1)).forEach((k) => {
            const inst = instantOf(perPlatform ? (times[k] ?? when) : when, zoneInfo.offset);
            if (!inst) out.push(`${perPlatform ? labelOf(k) + ": " : ""}Isi tanggal tayang.`);
            else if (inst.getTime() < minInstant) out.push(`${perPlatform ? labelOf(k) + ": " : ""}Jam tayang minimal 5 menit dari sekarang.`);
        });
        return out;
    }, [mode, perPlatform, ordered, times, when, zoneInfo.offset, minInstant, labelOf]);

    const suggestTimes = async () => {
        if (!ordered.length) return;
        setSuggesting(true);
        try {
            const qs = new URLSearchParams({ date: when.date });
            ordered.forEach((k) => qs.append("platforms[]", k));
            const res = await fetch(`/agen/upload/suggest-times?${qs.toString()}`, { credentials: "same-origin", headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } });
            const d = (await res.json().catch(() => null)) as {
                message?: string;
                times?: Partial<Record<PlatformKey, { date: string | null; time: string | null; reason: string }>>;
            } | null;
            if (!res.ok || !d?.times) {
                setTiktokError(d?.message ?? "Gagal memuat saran jam tayang terbaik. Coba lagi.");
                return;
            }
            const next: Partial<Record<PlatformKey, When>> = { ...times };
            ordered.forEach((k) => {
                const s = d.times?.[k];
                if (s?.date && s.time) {
                    // Saran dalam WIB, diubah ke zona yang dipilih.
                    const inst = instantOf({ date: s.date, hour: s.time.slice(0, 2), minute: s.time.slice(3, 5) }, 7);
                    if (inst) {
                        const t = new Date(inst.getTime() + zoneInfo.offset * 3_600_000);
                        next[k] = { date: `${t.getUTCFullYear()}-${pad(t.getUTCMonth() + 1)}-${pad(t.getUTCDate())}`, hour: pad(t.getUTCHours()), minute: pad(t.getUTCMinutes()) };
                    }
                }
            });
            setTimes(next);
            setPerPlatform(true);
        } catch {
            setTiktokError("Koneksi terputus saat mengambil saran jam tayang.");
        } finally {
            setSuggesting(false);
        }
    };

    /* -------------------------- Pemeriksaan -------------------------- */

    const platformProblems = useMemo(() => {
        const out: Partial<Record<PlatformKey, Problem[]>> = {};
        ordered.forEach((k) => {
            const fmt = formatFor(k);
            if (!fmt) {
                out[k] = [{ level: "error", text: `${labelOf(k)}: ${unavailableReason(type, kind, k)}` }];
                return;
            }
            if (kindError || media.length === 0) {
                out[k] = [];
                return;
            }
            out[k] = problemsFor(rules, kind, k, fmt, media, tiktokMax, labelOf(k)).map((p) => ({ ...p, text: `${labelOf(k)}: ${p.text}` }));
        });
        return out;
    }, [ordered, formatFor, kindError, media, rules, kind, tiktokMax, labelOf, type]);

    const issues = useMemo(() => {
        const out: string[] = [];
        if (!ordered.length) out.push("Pilih minimal satu akun tujuan.");
        if (kindError) out.push(kindError);
        if (uploading) out.push("Tunggu unggahan selesai.");
        if (media.some((m) => m.state === "error")) out.push("Ada file yang gagal diunggah. Ulangi atau hapus.");
        Object.values(platformProblems).forEach((list) => list?.forEach((p) => p.level === "error" && out.push(p.text)));
        ordered.forEach((k) => {
            const text = captionFor(k);
            if (text.length > limitOf(k)) out.push(`Caption ${labelOf(k)} melebihi ${limitOf(k).toLocaleString("id-ID")} karakter.`);
            if (kind === "teks" && !text.trim()) out.push(`Postingan teks butuh caption untuk ${labelOf(k)}.`);
        });
        if (comment.length > rules.comment_max) out.push(`Komentar pertama maksimal ${rules.comment_max} karakter.`);
        return [...new Set(out)];
    }, [ordered, kindError, uploading, media, platformProblems, caption, captions, custom, kind, comment, rules.comment_max]);

    const publishIssues = useMemo(() => {
        const out = [...scheduleErrors];
        if (tiktokDirect) {
            if (!tiktok.privacy_level) out.push("TikTok: pilih siapa yang boleh melihat.");
            if (!tiktok.consent) out.push("TikTok: centang persetujuan Music Usage Confirmation.");
        }
        return out;
    }, [scheduleErrors, tiktokDirect, tiktok.privacy_level, tiktok.consent]);

    const allIssues = mode === "draft" ? issues : approver ? [...issues, ...publishIssues] : [...issues, ...scheduleErrors];
    const warnings = useMemo(
        () => [...new Set(Object.values(platformProblems).flatMap((list) => (list ?? []).filter((p) => p.level === "warning").map((p) => p.text)))],
        [platformProblems],
    );
    const dirty = media.length > 0 || caption.trim() !== "" || title.trim() !== "" || Object.values(captions).some((c) => (c ?? "").trim() !== "");

    /* -------------------------- Kirim -------------------------- */

    const reset = () => {
        media.forEach((m) => m.file && URL.revokeObjectURL(m.preview));
        setMedia([]);
        setTitle("");
        setCaption("");
        setCaptions({});
        setCustom(false);
        setComment("");
        setTimes({});
        setPerPlatform(false);
        setFileErrors([]);
        setAiNote(null);
        setServerErrors([]);
        setTiktok((t) => ({ ...t, consent: false }));
        try {
            window.localStorage.removeItem(STORAGE_KEY);
        } catch {
            // Abaikan.
        }
    };

    const submit = (m: Mode) => {
        const payloadTimes: Partial<Record<PlatformKey, string>> = {};
        if (m === "schedule") {
            ordered.forEach((k) => {
                const inst = instantOf(whenFor(k), zoneInfo.offset);
                if (inst) payloadTimes[k] = wibString(inst);
            });
        }
        // Usulan karyawan dikirim sebagai draf dengan jam yang dipilih.
        const sendMode: Mode = approver ? m : "draft";
        const payload = {
            type,
            title: title.trim(),
            platforms: ordered,
            tiktok_format: tiktokFormat,
            captions: Object.fromEntries(ordered.map((k) => [k, captionFor(k)])),
            comments: Object.fromEntries(commentTargets.map((k) => [k, comment])),
            mode: sendMode,
            times: payloadTimes,
            media: media.map((x) => ({ path: x.path, type: x.type, name: x.name, duration: x.duration, width: x.width, height: x.height })),
            ...(tiktokDirect && sendMode !== "draft" ? { tiktok } : {}),
        };
        setSubmitting(true);
        setServerErrors([]);
        router.post("/agen/upload/compose", payload as never, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const flash = (page.props as { flash?: { success?: string | null; error?: string | null } }).flash;
                const err = flash?.error ?? "";
                // Draf sudah tersimpan di server walau sebagian platform gagal dijadwalkan: form dikosongkan.
                const saved = !!flash?.success || err.startsWith("Belum ada yang dijadwalkan") || err.startsWith("Terjadwal.") || err.startsWith("Masuk antrean");
                setConfirm(null);
                if (saved) {
                    reset();
                    onDone();
                } else if (err) {
                    setServerErrors([err]);
                }
            },
            onError: (errors) => {
                setConfirm(null);
                setServerErrors(Object.values(errors).map(String));
            },
            onFinish: () => setSubmitting(false),
        });
    };

    const primaryLabel = !approver ? "Kirim untuk disetujui" : mode === "now" ? "Posting sekarang" : mode === "schedule" ? "Jadwalkan" : "Simpan draf";
    const PrimaryIcon = !approver ? Send : mode === "now" ? Send : mode === "schedule" ? CalendarDays : Save;

    /* -------------------------- Tampilan -------------------------- */

    const previewPlatform = previewTab && ordered.includes(previewTab) ? previewTab : ordered[0] ?? "instagram";
    const previewMedia = media.map((m) => ({ url: m.preview, type: m.type }));

    const summaryWhen = (k: PlatformKey): string => {
        if (mode === "now") return "Sekitar 6 menit setelah dikirim";
        if (mode === "draft") return "Diatur saat disetujui";
        const inst = instantOf(whenFor(k), zoneInfo.offset);
        return inst ? longDate(inst, zoneInfo) : "Belum diisi";
    };

    const accountsPanel = (
        <div ref={accountsRef} className="relative">
            <button
                type="button"
                aria-haspopup="listbox"
                aria-expanded={accountsOpen}
                onClick={() => setAccountsOpen(!accountsOpen)}
                className="flex min-h-11 w-full items-center gap-2 rounded-lg border border-border-subtle bg-surface px-3 py-2 text-left transition hover:border-navy/30 focus-visible:ring-2 focus-visible:ring-navy/20 focus-visible:outline-none"
            >
                {ordered.length === 0 ? (
                    <span className="text-[14px] text-text-muted">Pilih akun tujuan</span>
                ) : (
                    <span className="flex min-w-0 flex-1 flex-wrap items-center gap-1.5">
                        {ordered.map((k) => (
                            <span key={k} className="inline-flex items-center gap-1.5 rounded-full bg-[#E9EDF7] py-0.5 pr-2.5 pl-0.5 text-[12.5px] font-medium text-navy">
                                <PlatformGlyph platform={k} className="h-5 w-5" />
                                {labelOf(k)}
                            </span>
                        ))}
                    </span>
                )}
                <ChevronDown className={`ml-auto h-4 w-4 shrink-0 text-text-muted transition ${accountsOpen ? "rotate-180" : ""}`} />
            </button>
            {accountsOpen && (
                <div role="listbox" aria-multiselectable="true" className="absolute inset-x-0 top-full z-30 mt-1.5 overflow-hidden rounded-xl border border-border-subtle bg-surface shadow-lg">
                    {[
                        { title: "Meta", keys: META_KEYS },
                        { title: "TikTok", keys: ["tiktok"] as PlatformKey[] },
                    ].map((group) => (
                        <div key={group.title} className="border-b border-border-subtle last:border-b-0">
                            <p className="bg-surface-muted/60 px-3.5 py-1.5 text-[11px] font-semibold tracking-[0.08em] text-text-muted uppercase">{group.title}</p>
                            {group.keys.map((k) => {
                                const conn = connections[k];
                                const fmt = formatOf(type, kind, k, tiktokFormat, allowedFor(k, kind));
                                const typeOk = !(type === "story" && (k === "threads" || k === "tiktok"));
                                const on = selected.includes(k);
                                const q = quotas[k];
                                return (
                                    <div key={k} className={`flex items-center gap-3 px-3.5 py-2.5 ${typeOk ? "hover:bg-surface-muted/50" : "opacity-55"}`}>
                                        <label className={`flex min-w-0 flex-1 items-center gap-3 ${typeOk ? "cursor-pointer" : "cursor-not-allowed"}`}>
                                            <input
                                                type="checkbox"
                                                className="h-4 w-4 rounded accent-navy"
                                                checked={on}
                                                disabled={!typeOk}
                                                onChange={(e) => setSelected((prev) => (e.target.checked ? [...prev, k] : prev.filter((x) => x !== k)))}
                                            />
                                            <span className="relative">
                                                <span className="inline-flex h-9 w-9 items-center justify-center rounded-full bg-navy text-[13px] font-semibold text-white">
                                                    {(conn.account ?? labelOf(k))[0]?.toUpperCase()}
                                                </span>
                                                <span className="absolute -right-1 -bottom-1 rounded-full bg-surface p-px">
                                                    <PlatformGlyph platform={k} className="h-4 w-4" />
                                                </span>
                                            </span>
                                            <span className="min-w-0">
                                                <span className="block truncate text-[13.5px] font-medium text-text-primary">{conn.account ?? labelOf(k)}</span>
                                                <span className="block truncate text-[12px] text-text-muted">
                                                    {labelOf(k)}
                                                    {conn.account ? ` · @${conn.account.replace(/^@/, "").replace(/\s+/g, "").toLowerCase()}` : ""}
                                                    {typeOk && fmt ? ` · ${rules.format_labels[fmt] ?? fmt}` : ""}
                                                    {!typeOk ? " · Tidak menerima Story" : ""}
                                                    {typeOk && !fmt ? ` · ${unavailableReason(type, kind, k)}` : ""}
                                                </span>
                                            </span>
                                        </label>
                                        {conn.ready && conn.problem ? (
                                            <span className="flex max-w-[45%] shrink-0 flex-col items-end text-right" title={conn.problem}>
                                                <span className="inline-flex items-center gap-1 text-[12px] font-medium text-red-700">
                                                    <AlertTriangle className="h-3.5 w-3.5" />
                                                    Perlu sambung ulang
                                                </span>
                                                <span className="line-clamp-2 text-[11px] text-text-muted">Platform menolak sambungan. Minta Administrator memeriksa ulang koneksi dan izin akun.</span>
                                            </span>
                                        ) : conn.ready ? (
                                            <span className="flex shrink-0 flex-col items-end">
                                                <span className="inline-flex items-center gap-1 text-[12px] font-medium text-emerald-700">
                                                    <CheckCircle2 className="h-3.5 w-3.5" />
                                                    Tersambung
                                                </span>
                                                {q && q.limit - q.used <= 5 && (
                                                    <span className="text-[11px] text-amber-700" title="Posting tetap gratis. Ini batas jumlah posting per 24 jam dari platform.">
                                                        Sisa {Math.max(0, q.limit - q.used)} posting, batas {k === "tiktok" ? "TikTok" : "Meta"}
                                                    </span>
                                                )}
                                            </span>
                                        ) : connectLinks?.[k] ? (
                                            <a href={connectLinks[k]} className="inline-flex shrink-0 items-center gap-1 rounded-lg border border-border-subtle px-2.5 py-1 text-[12px] font-medium text-navy hover:bg-surface-muted">
                                                <Link2 className="h-3.5 w-3.5" />
                                                Sambungkan
                                            </a>
                                        ) : (
                                            <span className="shrink-0 text-right text-[11.5px] leading-tight text-amber-700">
                                                Belum tersambung
                                                <br />
                                                <span className="text-text-muted">Minta Administrator</span>
                                            </span>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );

    const mediaCard = (
        <Card
            title="Media"
            hint={TYPES.find((t) => t.key === type)?.hint}
            action={
                <div className="flex gap-1.5">
                    <button type="button" className={btn.secondary} onClick={() => setLibraryOpen(true)} aria-label="Pilih dari Media Library">
                        <Images />
                        <span className="max-sm:hidden">Media Library</span>
                    </button>
                    {media.length > 0 && (type === "carousel" ? media.length < rules.carousel_max : true) && (
                        <button type="button" className={btn.secondary} onClick={() => inputRef.current?.click()}>
                            <ImagePlus />
                            {type === "carousel" ? "Tambah" : "Ganti"}
                        </button>
                    )}
                </div>
            }
        >
            <input
                ref={inputRef}
                type="file"
                className="sr-only"
                multiple={type === "carousel"}
                accept={acceptFor(type)}
                onChange={(e) => {
                    if (e.target.files) void addFiles(e.target.files);
                    e.target.value = "";
                }}
            />
            <input
                ref={replaceRef}
                type="file"
                className="sr-only"
                accept={acceptFor(type)}
                onChange={(e) => {
                    const f = e.target.files?.[0];
                    if (f && replaceId.current) void replaceFile(replaceId.current, f);
                    e.target.value = "";
                }}
            />
            {media.length === 0 ? (
                <div
                    onDragOver={(e) => {
                        e.preventDefault();
                        setDragging(true);
                    }}
                    onDragLeave={() => setDragging(false)}
                    onDrop={(e) => {
                        e.preventDefault();
                        setDragging(false);
                        if (e.dataTransfer.files.length) void addFiles(e.dataTransfer.files);
                    }}
                    className={`flex flex-col items-center justify-center rounded-xl border-2 border-dashed px-6 py-10 text-center transition ${
                        dragging ? "border-navy bg-[#E9EDF7]" : "border-border-subtle bg-surface-muted/40"
                    }`}
                >
                    <span className="flex h-12 w-12 items-center justify-center rounded-full bg-surface text-navy shadow-xs ring-1 ring-border-subtle">
                        <UploadCloud className="h-6 w-6" />
                    </span>
                    <p className="mt-3 text-[14px] font-medium text-text-primary">
                        {type === "post" ? "Tarik foto ke sini" : type === "reel" ? "Tarik video ke sini" : "Tarik foto atau video ke sini"}
                    </p>
                    <p className="mt-1 text-[12.5px] text-text-muted">
                        {type === "reel"
                            ? `MP4, MOV, atau WebM · maksimal ${rules.video_max_mb} MB`
                            : type === "post"
                              ? `JPG, PNG, atau WebP · maksimal ${rules.image_max_mb} MB`
                              : `JPG, PNG, WebP, MP4, MOV, atau WebM · video maksimal ${rules.video_max_mb} MB, foto ${rules.image_max_mb} MB`}
                    </p>
                    <button type="button" className={`${btn.primary} mt-4`} onClick={() => inputRef.current?.click()}>
                        <ImagePlus />
                        {type === "reel" ? "Tambah video" : type === "post" ? "Tambah foto" : "Tambah foto atau video"}
                    </button>
                    {type === "post" && <p className="mt-3 text-[12px] text-text-muted">Tanpa media, postingan menjadi teks saja untuk Facebook dan Threads.</p>}
                </div>
            ) : (
                <div
                    className={`grid gap-3 ${type === "carousel" ? "grid-cols-2 sm:grid-cols-3" : "grid-cols-1 sm:max-w-[260px]"}`}
                    onDragOver={(e) => e.preventDefault()}
                    onDrop={(e) => {
                        if (!dragId && e.dataTransfer.files.length) {
                            e.preventDefault();
                            void addFiles(e.dataTransfer.files);
                        }
                    }}
                >
                    {media.map((m, i) => (
                        <div
                            key={m.id}
                            draggable={type === "carousel"}
                            onDragStart={() => setDragId(m.id)}
                            onDragEnd={() => setDragId(null)}
                            onDragOver={(e) => e.preventDefault()}
                            onDrop={(e) => {
                                e.preventDefault();
                                if (dragId) move(dragId, i);
                                setDragId(null);
                            }}
                            className={`group overflow-hidden rounded-xl border bg-surface transition ${dragId === m.id ? "opacity-50" : ""} ${
                                m.state === "error" ? "border-red-300" : "border-border-subtle"
                            }`}
                        >
                            <div className={`relative bg-slate-900 ${type === "reel" || type === "story" ? "aspect-[9/16]" : "aspect-square"}`}>
                                {m.type === "video" ? (
                                    <video src={m.preview} className="h-full w-full object-cover" muted playsInline preload="metadata" />
                                ) : (
                                    <img src={m.preview} alt="" className="h-full w-full object-cover" />
                                )}
                                {type === "carousel" && (
                                    <span className="absolute top-2 left-2 flex h-6 min-w-6 items-center justify-center rounded-full bg-black/65 px-1.5 text-[11.5px] font-semibold text-white">
                                        {i + 1}
                                    </span>
                                )}
                                {m.type === "video" && (
                                    <span className="absolute bottom-2 left-2 inline-flex items-center gap-1 rounded-full bg-black/65 px-2 py-0.5 text-[11px] font-medium text-white">
                                        <Play className="h-3 w-3 fill-current" />
                                        {fmtDuration(m.duration) || "Video"}
                                    </span>
                                )}
                                <div className="absolute top-2 right-2 flex gap-1">
                                    {type === "carousel" && (
                                        <span className="hidden cursor-grab items-center rounded-full bg-black/65 p-1 text-white group-hover:flex" title="Tarik untuk mengubah urutan">
                                            <GripVertical className="h-3.5 w-3.5" />
                                        </span>
                                    )}
                                    <button
                                        type="button"
                                        aria-label={`Hapus ${m.name}`}
                                        onClick={() => removeMedia(m.id)}
                                        className="flex h-6 w-6 items-center justify-center rounded-full bg-black/65 text-white hover:bg-black/80"
                                    >
                                        <X className="h-3.5 w-3.5" />
                                    </button>
                                </div>
                                {m.state === "uploading" && (
                                    <div className="absolute inset-x-0 bottom-0 h-1 bg-white/30">
                                        <div className="h-full bg-white transition-all" style={{ width: `${m.progress}%` }} />
                                    </div>
                                )}
                            </div>
                            <div className="space-y-1 px-2.5 py-2">
                                <p className="truncate text-[12.5px] font-medium text-text-primary" title={m.name}>
                                    {m.name}
                                </p>
                                <p className="text-[11.5px] text-text-muted">
                                    {[ratioLabel(m.width, m.height), m.width && m.height ? `${m.width}x${m.height}` : "", fmtMb(m.size)].filter(Boolean).join(" · ")}
                                </p>
                                {m.state === "uploading" && (
                                    <p className="flex items-center gap-1 text-[11.5px] text-sky-700">
                                        <Loader2 className="h-3 w-3 animate-spin" />
                                        Mengunggah {m.progress}%
                                    </p>
                                )}
                                {m.state === "error" && <p className="text-[11.5px] text-red-600">{m.error}</p>}
                                <div className="flex items-center gap-1 pt-0.5">
                                    {m.state === "error" && m.file && (
                                        <button type="button" className="inline-flex items-center gap-1 rounded-md px-1.5 py-1 text-[11.5px] text-navy hover:bg-surface-muted" onClick={() => void upload(m)}>
                                            <RotateCcw className="h-3 w-3" />
                                            Ulangi
                                        </button>
                                    )}
                                    <button
                                        type="button"
                                        className="inline-flex items-center gap-1 rounded-md px-1.5 py-1 text-[11.5px] text-text-muted hover:bg-surface-muted hover:text-text-primary"
                                        onClick={() => {
                                            replaceId.current = m.id;
                                            replaceRef.current?.click();
                                        }}
                                    >
                                        <Replace className="h-3 w-3" />
                                        Ganti
                                    </button>
                                    {type === "carousel" && (
                                        <span className="ml-auto flex">
                                            <button type="button" aria-label="Geser ke kiri" disabled={i === 0} onClick={() => move(m.id, i - 1)} className="rounded-md p-1 text-text-muted hover:bg-surface-muted disabled:opacity-30">
                                                <ChevronLeft className="h-3.5 w-3.5" />
                                            </button>
                                            <button
                                                type="button"
                                                aria-label="Geser ke kanan"
                                                disabled={i === media.length - 1}
                                                onClick={() => move(m.id, i + 1)}
                                                className="rounded-md p-1 text-text-muted hover:bg-surface-muted disabled:opacity-30"
                                            >
                                                <ChevronRight className="h-3.5 w-3.5" />
                                            </button>
                                        </span>
                                    )}
                                </div>
                            </div>
                        </div>
                    ))}
                    {type === "carousel" && media.length < rules.carousel_max && (
                        <button
                            type="button"
                            onClick={() => inputRef.current?.click()}
                            className="flex min-h-[160px] flex-col items-center justify-center gap-1.5 rounded-xl border-2 border-dashed border-border-subtle text-[12.5px] text-text-muted transition hover:border-navy/40 hover:text-navy"
                        >
                            <ImagePlus className="h-5 w-5" />
                            Tambah media
                            <span className="text-[11px]">
                                {media.length} dari {rules.carousel_max}
                            </span>
                        </button>
                    )}
                </div>
            )}
            {(fileErrors.length > 0 || kindError) && media.length > 0 && (
                <ul className="mt-3 space-y-1">
                    {[...(kindError ? [kindError] : []), ...fileErrors].map((t) => (
                        <li key={t} className="flex items-start gap-1.5 text-[12.5px] text-red-600">
                            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            {t}
                        </li>
                    ))}
                </ul>
            )}
            {fileErrors.length > 0 && media.length === 0 && (
                <ul className="mt-3 space-y-1">
                    {fileErrors.map((t) => (
                        <li key={t} className="flex items-start gap-1.5 text-[12.5px] text-red-600">
                            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            {t}
                        </li>
                    ))}
                </ul>
            )}
            {warnings.length > 0 && (
                <ul className="mt-3 space-y-1">
                    {warnings.map((t) => (
                        <li key={t} className="flex items-start gap-1.5 text-[12.5px] text-amber-700">
                            <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            {t}
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );

    const detailCard = (
        <Card
            title="Detail konten"
            hint="Caption yang sama untuk semua akun, atau sesuaikan per platform."
            action={
                <button type="button" className={btn.secondary} onClick={() => void writeWithAi()} disabled={aiBusy}>
                    {aiBusy ? <Loader2 className="animate-spin" /> : <WandSparkles />}
                    Tulis dengan AI
                </button>
            }
        >
            <div className="space-y-4">
                <div>
                    <label htmlFor="cc-title" className="mb-1.5 block text-[13px] font-medium text-text-primary">
                        Judul konten
                    </label>
                    <input id="cc-title" className={fieldCls} value={title} maxLength={200} onChange={(e) => setTitle(e.target.value)} placeholder="Contoh: Rutinitas pagi pakai Face Wash" />
                    <p className="mt-1 text-[12px] text-text-muted">Untuk spreadsheet dan Content Planner. Kosongkan untuk memakai kalimat pertama caption.</p>
                </div>

                {aiNote && (
                    <p className={`flex items-start gap-1.5 rounded-lg px-3 py-2 text-[12.5px] ${aiNote.tone === "ok" ? "bg-emerald-50 text-emerald-800" : "bg-amber-50 text-amber-800"}`}>
                        {aiNote.tone === "ok" ? <CheckCircle2 className="mt-0.5 h-3.5 w-3.5 shrink-0" /> : <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />}
                        {aiNote.text}
                    </p>
                )}

                {!custom || ordered.length < 2 ? (
                    <div>
                        <label htmlFor="cc-caption" className="mb-1.5 block text-[13px] font-medium text-text-primary">
                            Caption
                        </label>
                        <CaptionEditor
                            id="cc-caption"
                            value={caption}
                            onChange={setCaption}
                            limit={sharedLimit}
                            limitLabel={sharedLimitOwner ? `${labelOf(sharedLimitOwner)}, ${sharedLimit.toLocaleString("id-ID")} karakter` : `${sharedLimit} karakter`}
                            hashtags={hashtags}
                        />
                    </div>
                ) : (
                    <div>
                        <div role="tablist" aria-label="Caption per platform" className="no-scrollbar mb-2 flex gap-1 overflow-x-auto border-b border-border-subtle">
                            {ordered.map((k) => {
                                const active = k === activeCapTab;
                                const over = captionFor(k).length > limitOf(k);
                                return (
                                    <button
                                        key={k}
                                        type="button"
                                        role="tab"
                                        aria-selected={active}
                                        onClick={() => setCapTab(k)}
                                        className={`-mb-px inline-flex shrink-0 items-center gap-1.5 border-b-2 px-3 py-2 text-[13px] font-medium transition ${
                                            active ? "border-navy text-navy" : "border-transparent text-text-muted hover:text-text-primary"
                                        }`}
                                    >
                                        <PlatformGlyph platform={k} className="h-4 w-4" />
                                        {labelOf(k)}
                                        {over && <span className="h-1.5 w-1.5 rounded-full bg-red-500" />}
                                    </button>
                                );
                            })}
                        </div>
                        {activeCapTab && (
                            <CaptionEditor
                                key={activeCapTab}
                                id={`cc-caption-${activeCapTab}`}
                                value={captionFor(activeCapTab)}
                                onChange={(v) => setCaptions((prev) => ({ ...prev, [activeCapTab]: v }))}
                                limit={limitOf(activeCapTab)}
                                limitLabel={`${labelOf(activeCapTab)}, ${limitOf(activeCapTab).toLocaleString("id-ID")} karakter`}
                                hashtags={hashtags}
                            />
                        )}
                    </div>
                )}

                {ordered.length > 1 && <Switch on={custom} onChange={enableCustom} label="Sesuaikan caption untuk tiap platform" />}

                {commentTargets.length > 0 && (
                    <div>
                        <label htmlFor="cc-comment" className="mb-1.5 block text-[13px] font-medium text-text-primary">
                            Komentar pertama <span className="font-normal text-text-muted">, opsional</span>
                        </label>
                        <input
                            id="cc-comment"
                            className={fieldCls}
                            value={comment}
                            onChange={(e) => setComment(e.target.value)}
                            maxLength={rules.comment_max}
                            placeholder="Contoh: Cek produknya di sini https://..."
                        />
                        <p className="mt-1 text-[12px] text-text-muted">
                            Dikirim otomatis setelah tayang di {commentTargets.map(labelOf).join(" dan ")}. Cocok untuk link produk.
                        </p>
                    </div>
                )}
            </div>
        </Card>
    );

    const tiktokCard = selected.includes("tiktok") && type !== "story" && (
        <Card title="Pengaturan TikTok" hint="Aturan TikTok untuk aplikasi pihak ketiga: privasi dan persetujuan musik wajib dipilih sendiri.">
            <div className="space-y-4">
                <div className="grid gap-2 sm:grid-cols-2">
                    {(
                        [
                            { key: "langsung", title: "Posting langsung", text: "Tayang di TikTok pada jam yang dipilih." },
                            { key: "draf", title: "Kirim ke draf TikTok", text: "Masuk kotak draf aplikasi. Host menambah musik lalu memposting." },
                        ] as const
                    ).map((o) => {
                        const disabled = o.key === "draf" && !tiktokDraft.ready;
                        const on = tiktokFormat === o.key;
                        return (
                            <label
                                key={o.key}
                                className={`flex cursor-pointer items-start gap-2.5 rounded-lg border p-3 transition ${on ? "border-navy bg-[#E9EDF7]" : "border-border-subtle hover:border-navy/30"} ${
                                    disabled ? "cursor-not-allowed opacity-55" : ""
                                }`}
                            >
                                <input type="radio" name="tt-format" className="mt-0.5 accent-navy" checked={on} disabled={disabled} onChange={() => setTiktokFormat(o.key)} />
                                <span>
                                    <span className="block text-[13.5px] font-medium text-text-primary">{o.title}</span>
                                    <span className="block text-[12px] leading-snug text-text-muted">
                                        {disabled ? "Belum aktif. Owner atau Administrator mengaktifkan di menu Akun dan kuota." : o.text}
                                    </span>
                                </span>
                            </label>
                        );
                    })}
                </div>
                {approver && tiktokDirect && mode !== "draft" && (
                    <div className="space-y-3 rounded-lg bg-surface-muted/50 p-3.5">
                        <div>
                            <label htmlFor="tt-privacy" className="mb-1.5 block text-[13px] font-medium text-text-primary">
                                Siapa yang boleh melihat
                            </label>
                            {privacyOptions ? (
                                <select id="tt-privacy" className={fieldCls} value={tiktok.privacy_level} onChange={(e) => setTiktok({ ...tiktok, privacy_level: e.target.value })}>
                                    <option value="">Pilih privasi</option>
                                    {privacyOptions.map((o) => (
                                        <option key={o} value={o}>
                                            {PRIVACY_LABEL[o] ?? o}
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <button type="button" className={btn.secondary} onClick={() => void loadPrivacy()} disabled={!connections.tiktok.ready}>
                                    Muat pilihan privasi dari TikTok
                                </button>
                            )}
                            {tiktokError && <p className="mt-1 text-[12px] text-red-600">{tiktokError}</p>}
                        </div>
                        <div className="flex flex-wrap gap-x-5 gap-y-2 text-[13px]">
                            {(kind === "video" ? (["allow_comment", "allow_duet", "allow_stitch"] as const) : (["allow_comment"] as const)).map((k) => (
                                <label key={k} className="inline-flex items-center gap-2">
                                    <input type="checkbox" className="accent-navy" checked={tiktok[k]} onChange={(e) => setTiktok({ ...tiktok, [k]: e.target.checked })} />
                                    Izinkan {k === "allow_comment" ? "komentar" : k === "allow_duet" ? "duet" : "stitch"}
                                </label>
                            ))}
                        </div>
                        <div className="space-y-1.5 text-[13px]">
                            <label className="flex items-start gap-2">
                                <input type="checkbox" className="mt-0.5 accent-navy" checked={tiktok.brand_organic} onChange={(e) => setTiktok({ ...tiktok, brand_organic: e.target.checked })} />
                                Mempromosikan brand sendiri
                            </label>
                            <label className="flex items-start gap-2">
                                <input type="checkbox" className="mt-0.5 accent-navy" checked={tiktok.brand_content} onChange={(e) => setTiktok({ ...tiktok, brand_content: e.target.checked })} />
                                Konten bermerek, kerja sama berbayar
                            </label>
                            <label className="flex items-start gap-2">
                                <input type="checkbox" className="mt-0.5 accent-navy" checked={tiktok.consent} onChange={(e) => setTiktok({ ...tiktok, consent: e.target.checked })} />
                                Saya setuju dengan Music Usage Confirmation TikTok.
                            </label>
                        </div>
                    </div>
                )}
            </div>
        </Card>
    );

    const timeRow = (value: When, onChange: (w: When) => void, idPrefix: string) => (
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1fr)]">
            <label className="sr-only" htmlFor={`${idPrefix}-date`}>
                Tanggal
            </label>
            <input id={`${idPrefix}-date`} type="date" className={`${fieldCls} col-span-2 sm:col-span-1`} value={value.date} min={whenFromNow(0, zoneInfo.offset).date} onChange={(e) => onChange({ ...value, date: e.target.value })} />
            <label className="sr-only" htmlFor={`${idPrefix}-hour`}>
                Jam
            </label>
            <select id={`${idPrefix}-hour`} className={fieldCls} value={value.hour} onChange={(e) => onChange({ ...value, hour: e.target.value })}>
                {HOURS.map((h) => (
                    <option key={h} value={h}>
                        {h}
                    </option>
                ))}
            </select>
            <label className="sr-only" htmlFor={`${idPrefix}-minute`}>
                Menit
            </label>
            <select id={`${idPrefix}-minute`} className={fieldCls} value={value.minute} onChange={(e) => onChange({ ...value, minute: e.target.value })}>
                {[...new Set([...MINUTES, value.minute])].sort().map((m) => (
                    <option key={m} value={m}>
                        {m}
                    </option>
                ))}
            </select>
        </div>
    );

    const publishCard = (
        <Card
            title={approver ? "Opsi publikasi" : "Jadwal yang diusulkan"}
            hint={approver ? "Tidak ada yang tayang sebelum Anda menekan tombol di bawah." : "Pilih tanggal dan jam tayang. Konten tayang setelah disetujui Owner atau tim yang berizin."}
        >
            {!approver && (
                <p className="mb-3 flex items-start gap-1.5 rounded-lg bg-[#E9EDF7] px-3 py-2 text-[12.5px] text-navy">
                    <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    Setelah dikirim, konten masuk antrean persetujuan. Kamu bisa melihat statusnya di Kalender.
                </p>
            )}
            {approver && (
            <div className="space-y-2" role="radiogroup" aria-label="Opsi publikasi">
                {(
                    [
                        { key: "now", icon: Send, title: "Posting sekarang", text: "Tayang sekitar 6 menit lagi. Ini batas tercepat aturan jadwal agar media sempat disiapkan." },
                        { key: "schedule", icon: CalendarDays, title: "Jadwalkan", text: "Pilih tanggal dan jam tayang, bisa berbeda per platform." },
                        { key: "draft", icon: Save, title: "Simpan sebagai draf", text: "Disimpan di Kelola konten untuk disetujui per platform nanti." },
                    ] as const
                ).map((o) => {
                    const on = mode === o.key;
                    return (
                        <label
                            key={o.key}
                            className={`flex cursor-pointer items-start gap-3 rounded-lg border p-3.5 transition ${on ? "border-navy bg-[#E9EDF7]" : "border-border-subtle hover:border-navy/30"}`}
                        >
                            <input type="radio" name="cc-mode" className="mt-1 accent-navy" checked={on} onChange={() => setMode(o.key)} />
                            <span className="min-w-0">
                                <span className="flex items-center gap-1.5 text-[14px] font-medium text-text-primary">
                                    <o.icon className="h-4 w-4 text-navy" />
                                    {o.title}
                                </span>
                                <span className="mt-0.5 block text-[12.5px] leading-snug text-text-muted">{o.text}</span>
                            </span>
                        </label>
                    );
                })}
            </div>
            )}

            {mode === "schedule" && (
                <div className={`space-y-3 rounded-lg border border-border-subtle p-4 ${approver ? "mt-4" : ""}`}>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <p className="text-[13px] font-medium text-text-primary">Tanggal dan jam tayang</p>
                        <button type="button" className={btn.ghost} onClick={() => void suggestTimes()} disabled={suggesting || !ordered.length}>
                            {suggesting ? <Loader2 className="animate-spin" /> : <Clock3 />}
                            Pakai jam terbaik dari data views
                        </button>
                    </div>
                    {!perPlatform || ordered.length < 2 ? (
                        timeRow(when, setWhen, "cc-when")
                    ) : (
                        <div className="space-y-2">
                            {ordered.map((k) => (
                                <div key={k} className="grid items-center gap-2 sm:grid-cols-[130px_minmax(0,1fr)]">
                                    <span className="flex items-center gap-2 text-[13px] font-medium text-text-primary">
                                        <PlatformGlyph platform={k} className="h-5 w-5" />
                                        {labelOf(k)}
                                    </span>
                                    {timeRow(times[k] ?? when, (w) => setTimes((prev) => ({ ...prev, [k]: w })), `cc-when-${k}`)}
                                </div>
                            ))}
                        </div>
                    )}
                    <div className="grid gap-2 sm:grid-cols-2">
                        <div>
                            <label htmlFor="cc-zone" className="mb-1 block text-[12px] text-text-muted">
                                Zona waktu
                            </label>
                            <select id="cc-zone" className={fieldCls} value={zone} onChange={(e) => setZone(e.target.value as Zone)}>
                                {ZONES.map((z) => (
                                    <option key={z.key} value={z.key}>
                                        {z.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {ordered.length > 1 && (
                            <div className="flex items-end pb-2">
                                <Switch on={perPlatform} onChange={setPerPlatform} label="Jam berbeda per platform" />
                            </div>
                        )}
                    </div>
                    {scheduleErrors.length > 0 ? (
                        scheduleErrors.map((t) => (
                            <p key={t} className="flex items-center gap-1.5 text-[12.5px] text-red-600">
                                <AlertTriangle className="h-3.5 w-3.5" />
                                {t}
                            </p>
                        ))
                    ) : ordered.length === 0 ? null : (
                        <ul className="space-y-1 rounded-lg bg-surface-muted/60 px-3 py-2 text-[12.5px] text-text-primary">
                            {(perPlatform ? ordered : ordered.slice(0, 1)).map((k) => (
                                <li key={k} className="flex items-center gap-1.5">
                                    <CalendarDays className="h-3.5 w-3.5 text-navy" />
                                    {perPlatform ? `${labelOf(k)}: ` : "Tayang "}
                                    {summaryWhen(k)}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}

            {approver && !publishHere && mode !== "draft" && (
                <p className="mt-3 flex items-start gap-1.5 rounded-lg bg-amber-50 px-3 py-2 text-[12.5px] text-amber-800">
                    <Info className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    Mesin posting hanya berjalan di server hosting. Di komputer ini jadwal tersimpan, tapi tidak akan tayang.
                </p>
            )}
        </Card>
    );

    const previewCard = (
        <section className="rounded-xl border border-border-subtle bg-surface shadow-xs">
            <div className="flex items-center justify-between gap-2 border-b border-border-subtle px-4 py-3">
                <h3 className="text-[16px] font-semibold text-text-primary">Pratinjau postingan</h3>
                <div className="flex rounded-lg border border-border-subtle p-0.5" role="radiogroup" aria-label="Ukuran pratinjau">
                    {(
                        [
                            { key: "mobile", icon: Smartphone, label: "Pratinjau HP" },
                            { key: "desktop", icon: Monitor, label: "Pratinjau komputer" },
                        ] as const
                    ).map((d) => (
                        <button
                            key={d.key}
                            type="button"
                            role="radio"
                            aria-checked={device === d.key}
                            aria-label={d.label}
                            title={d.label}
                            onClick={() => setDevice(d.key)}
                            className={`flex h-7 w-8 items-center justify-center rounded-md transition ${device === d.key ? "bg-[#E9EDF7] text-navy" : "text-text-muted hover:text-text-primary"}`}
                        >
                            <d.icon className="h-4 w-4" />
                        </button>
                    ))}
                </div>
            </div>
            {ordered.length > 0 && (
                <div role="tablist" aria-label="Pratinjau per platform" className="no-scrollbar flex gap-1 overflow-x-auto border-b border-border-subtle px-3">
                    {ordered.map((k) => (
                        <button
                            key={k}
                            type="button"
                            role="tab"
                            aria-selected={previewPlatform === k}
                            onClick={() => setPreviewTab(k)}
                            className={`-mb-px inline-flex shrink-0 items-center gap-1.5 border-b-2 px-2.5 py-2.5 text-[13px] font-medium transition ${
                                previewPlatform === k ? "border-navy text-navy" : "border-transparent text-text-muted hover:text-text-primary"
                            }`}
                        >
                            <PlatformGlyph platform={k} className="h-4 w-4" />
                            {labelOf(k)}
                            <span className="hidden text-[11.5px] font-normal text-text-muted 2xl:inline">{(() => {
                                const f = formatFor(k);
                                return f ? (k === "threads" && f === "feed" ? "Postingan" : rules.format_labels[f] ?? f) : "";
                            })()}</span>
                        </button>
                    ))}
                </div>
            )}
            <div className="flex min-h-[420px] items-start justify-center overflow-x-auto bg-[#F3F5F8] px-3 py-6">
                {ordered.length === 0 ? (
                    <p className="self-center text-center text-[13px] text-text-muted">Pilih akun tujuan untuk melihat pratinjau.</p>
                ) : formatFor(previewPlatform) === null ? (
                    <p className="max-w-[260px] self-center text-center text-[13px] text-text-muted">
                        {labelOf(previewPlatform)}: {unavailableReason(type, kind, previewPlatform)}
                    </p>
                ) : (
                    <PostPreview
                        platform={previewPlatform}
                        surface={surfaceOf(type, kind, previewPlatform)}
                        kind={kind}
                        media={previewMedia}
                        caption={captionFor(previewPlatform)}
                        account={accountOf(previewPlatform)}
                        device={device}
                    />
                )}
            </div>
            <p className="flex items-center gap-1.5 border-t border-border-subtle px-4 py-2.5 text-[12px] text-text-muted">
                <Info className="h-3.5 w-3.5 shrink-0" />
                Perkiraan tampilan. Hasil di aplikasi bisa sedikit berbeda.
            </p>
        </section>
    );

    return (
        <div className="flex min-h-full flex-col">
            {/* Bar pilih jenis konten: menempel rapi di atas agar tidak pernah terpotong saat scroll */}
            <div className="sticky top-0 z-20 flex flex-wrap items-center justify-between gap-2.5 border-b border-border-subtle bg-surface px-3 py-2.5 sm:px-5">
                <div
                    role="radiogroup"
                    aria-label="Jenis konten"
                    className="no-scrollbar inline-flex max-w-full items-center gap-1 overflow-x-auto rounded-lg bg-slate-100/90 p-1"
                >
                    {TYPES.map((t) => {
                        const on = type === t.key;
                        return (
                            <button
                                key={t.key}
                                type="button"
                                role="radio"
                                aria-checked={on}
                                onClick={() => changeType(t.key)}
                                className={`inline-flex h-8 shrink-0 items-center gap-1.5 rounded-md px-3 text-[12.5px] font-medium transition ${
                                    on
                                        ? "bg-navy font-semibold text-white shadow-2xs"
                                        : "text-text-muted hover:bg-surface/80 hover:text-text-primary"
                                }`}
                            >
                                <t.icon className="h-3.5 w-3.5" />
                                {t.label}
                            </button>
                        );
                    })}
                </div>
                <div className="flex rounded-lg border border-slate-200 bg-surface p-0.5 lg:hidden" role="tablist" aria-label="Tampilan form">
                    {(
                        [
                            { key: "edit", label: "Edit" },
                            { key: "preview", label: "Pratinjau" },
                        ] as const
                    ).map((v) => (
                        <button
                            key={v.key}
                            type="button"
                            role="tab"
                            aria-selected={mobileView === v.key}
                            onClick={() => setMobileView(v.key)}
                            className={`h-7 rounded-md px-3 text-[12.5px] font-medium ${mobileView === v.key ? "bg-navy/10 font-semibold text-navy" : "text-text-muted"}`}
                        >
                            {v.label}
                        </button>
                    ))}
                </div>
            </div>

            <div className="flex-1 space-y-4 p-3 sm:p-5">
                <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,58fr)_minmax(0,42fr)]">
                    <div className={`space-y-4 ${mobileView === "preview" ? "max-lg:hidden" : ""}`}>
                        <Card title="Posting ke" hint="Pilih satu atau beberapa akun. Meta dan TikTok diatur terpisah.">
                            {accountsPanel}
                            {ordered.some((k) => !connections[k].ready) && (
                                <p className="mt-2 flex items-start gap-1.5 text-[12.5px] text-amber-700">
                                    <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                    {ordered.filter((k) => !connections[k].ready).map(labelOf).join(", ")} belum tersambung. Draf tetap bisa dibuat, tapi tidak bisa tayang sebelum akun disambungkan.
                                </p>
                            )}
                            {selected.includes("tiktok") && tiktokFormat === "draf" && type !== "story" && (
                                <p className="mt-2 flex items-start gap-1.5 text-[12.5px] text-text-muted">
                                    <Inbox className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                    TikTok dikirim ke kotak draf aplikasi, bukan langsung tayang.
                                </p>
                            )}
                        </Card>
                        {mediaCard}
                        {detailCard}
                        {tiktokCard}
                        {publishCard}
                    </div>
                    <div className={`lg:sticky lg:top-[4.25rem] ${mobileView === "edit" ? "max-lg:hidden" : ""}`}>{previewCard}</div>
                </div>

                {serverErrors.length > 0 && (
                    <div className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-[13px] text-red-800">
                        {serverErrors.map((t) => (
                            <p key={t} className="flex items-start gap-1.5">
                                <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
                                {t}
                            </p>
                        ))}
                    </div>
                )}
            </div>

            {/* Bilah aksi (utuh di dasar panel & aman dari tombol Asisten AI di pojok kanan bawah) */}
            <div className="sticky bottom-0 z-20 border-t border-border-subtle bg-surface px-3 py-2.5 pr-16 sm:px-5 sm:pr-20">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-2">
                    <div className="relative min-w-0 max-sm:w-full sm:flex-1">
                        {allIssues.length > 0 ? (
                            <button type="button" onClick={() => setIssuesOpen(!issuesOpen)} className="inline-flex items-center gap-1.5 text-[13px] font-medium text-amber-700">
                                <AlertTriangle className="h-4 w-4" />
                                {allIssues.length} hal perlu dibereskan
                                <ChevronDown className={`h-3.5 w-3.5 transition ${issuesOpen ? "rotate-180" : ""}`} />
                            </button>
                        ) : (
                            <span className="inline-flex items-center gap-1.5 text-[13px] text-emerald-700">
                                <CheckCircle2 className="h-4 w-4" />
                                Siap. Draf form tersimpan otomatis di perangkat ini.
                            </span>
                        )}
                        {issuesOpen && allIssues.length > 0 && (
                            <ul className="absolute bottom-full left-0 z-30 mb-2 w-[min(420px,85vw)] space-y-1.5 rounded-xl border border-border-subtle bg-surface p-3 text-[12.5px] text-text-primary shadow-lg">
                                {allIssues.map((t) => (
                                    <li key={t} className="flex items-start gap-1.5">
                                        <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0 text-amber-600" />
                                        {t}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                    <button
                        type="button"
                        className={btn.ghost}
                        disabled={submitting}
                        aria-label="Batal"
                        onClick={() => {
                            if (!dirty || window.confirm("Buang konten yang sedang dibuat?")) reset();
                        }}
                    >
                        <Trash2 />
                        <span className="max-sm:hidden">Batal</span>
                    </button>
                    {approver && mode !== "draft" && (
                        <button type="button" className={btn.secondary} disabled={submitting || issues.length > 0} onClick={() => setConfirm("draft")}>
                            <Save />
                            <span className="max-sm:hidden">Simpan draf</span>
                            <span className="sm:hidden">Draf</span>
                        </button>
                    )}
                    <button type="button" className={`${btn.primary} max-sm:flex-1`} disabled={submitting || allIssues.length > 0} onClick={() => setConfirm(mode)}>
                        {submitting ? <Loader2 className="animate-spin" /> : <PrimaryIcon />}
                        {primaryLabel}
                    </button>
                </div>
            </div>

            {libraryOpen && (
                <LibraryPicker
                    max={type === "carousel" ? Math.max(1, rules.carousel_max - media.length) : 1}
                    accept={type === "reel" ? "video" : type === "post" ? "image" : "any"}
                    onClose={() => setLibraryOpen(false)}
                    onPick={(picked, errors) => {
                        setLibraryOpen(false);
                        addLibrary(picked, errors);
                    }}
                />
            )}

            {confirm && (
                <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-950/45 p-0 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-labelledby="cc-confirm-title">
                    <div className="max-h-[90dvh] w-full max-w-lg overflow-y-auto rounded-t-[12px] border border-border-subtle bg-surface shadow-lg sm:rounded-[12px]">
                        <div className="flex items-center justify-between border-b border-border-subtle px-5 py-4">
                            <h3 id="cc-confirm-title" className="text-[16px] font-semibold text-text-primary">
                                {!approver ? "Kirim untuk disetujui?" : confirm === "now" ? "Posting sekarang?" : confirm === "schedule" ? "Jadwalkan konten ini?" : "Simpan sebagai draf?"}
                            </h3>
                            <button type="button" aria-label="Tutup" onClick={() => setConfirm(null)} className="rounded-lg p-1.5 text-text-muted hover:bg-surface-muted">
                                <X className="h-4 w-4" />
                            </button>
                        </div>
                        <dl className="space-y-3.5 px-5 py-4 text-[13.5px]">
                            <div className="flex justify-between gap-3">
                                <dt className="text-text-muted">Jenis</dt>
                                <dd className="font-medium">{typeLabel}</dd>
                            </div>
                            <div className="flex justify-between gap-3">
                                <dt className="text-text-muted">Media</dt>
                                <dd className="flex gap-1">
                                    {media.length === 0 ? (
                                        <span className="font-medium">Teks saja</span>
                                    ) : (
                                        media.slice(0, 5).map((m) => (
                                            <span key={m.id} className="h-9 w-9 overflow-hidden rounded-md bg-slate-200">
                                                {m.type === "video" ? <video src={m.preview} className="h-full w-full object-cover" muted /> : <img src={m.preview} alt="" className="h-full w-full object-cover" />}
                                            </span>
                                        ))
                                    )}
                                </dd>
                            </div>
                            <div>
                                <dt className="mb-1.5 text-text-muted">Akun dan waktu tayang</dt>
                                <dd className="space-y-1.5">
                                    {ordered.map((k) => {
                                        const f = formatFor(k);
                                        return (
                                            <div key={k} className="flex items-center gap-2 rounded-lg bg-surface-muted/60 px-3 py-2">
                                                <PlatformGlyph platform={k} className="h-5 w-5" />
                                                <span className="min-w-0 flex-1">
                                                    <span className="block font-medium">
                                                        {labelOf(k)} · {f ? (k === "threads" && f === "feed" ? "Postingan" : rules.format_labels[f] ?? f) : ""}
                                                    </span>
                                                    <span className="block text-[12px] text-text-muted">
                                                        {confirm === "draft" ? "Jam diatur saat disetujui" : confirm === "now" ? "Sekitar 6 menit setelah dikirim" : summaryWhen(k)}
                                                    </span>
                                                </span>
                                            </div>
                                        );
                                    })}
                                </dd>
                            </div>
                            <div>
                                <dt className="mb-1 text-text-muted">Caption</dt>
                                <dd className="max-h-28 overflow-y-auto rounded-lg border border-border-subtle px-3 py-2 text-[12.5px] whitespace-pre-line">
                                    {custom && ordered.length > 1
                                        ? ordered.map((k) => `${labelOf(k)}: ${captionFor(k) || "kosong"}`).join("\n\n")
                                        : caption || "Tanpa caption"}
                                </dd>
                            </div>
                            {approver && tiktokDirect && confirm !== "draft" && (
                                <div className="flex justify-between gap-3">
                                    <dt className="text-text-muted">Privasi TikTok</dt>
                                    <dd className="font-medium">{PRIVACY_LABEL[tiktok.privacy_level] ?? tiktok.privacy_level}</dd>
                                </div>
                            )}
                        </dl>
                        <p className="px-5 text-[12.5px] text-text-muted">
                            {!approver
                                ? "Belum ada yang tayang. Owner atau tim yang berizin akan memeriksa lalu menyetujui per platform."
                                : confirm === "draft"
                                ? "Belum ada yang tayang. Draf bisa disetujui per platform di Kelola konten."
                                : "Anda menyetujui konten ini atas nama sendiri. Status tayang terlihat di Kelola konten."}
                        </p>
                        <div className="flex justify-end gap-2 px-5 py-4">
                            <button type="button" className={btn.secondary} onClick={() => setConfirm(null)} disabled={submitting}>
                                Kembali
                            </button>
                            <button type="button" className={btn.primary} onClick={() => submit(confirm)} disabled={submitting}>
                                {submitting ? <Loader2 className="animate-spin" /> : <Check />}
                                {!approver ? "Ya, kirim" : confirm === "now" ? "Ya, posting" : confirm === "schedule" ? "Ya, jadwalkan" : "Ya, simpan draf"}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
