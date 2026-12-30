import { Link, router, useForm, usePage } from "@inertiajs/react";
import {
    ChevronRight,
    FolderOpen,
    House,
    LayoutDashboard,
    MonitorSmartphone,
    Plug,
    Plus,
    ScrollText,
    Search,
    Sparkles,
    X,
    type LucideIcon,
} from "lucide-react";
import {
    createContext,
    useContext,
    useEffect,
    useState,
    type FormEvent,
    type ReactNode,
} from "react";
import ClaudeGate from "@/studio/components/claude-gate";
import { CommandPalette, type Command } from "@/studio/editor/command";
import DeviceGuard from "@/studio/editor/device-guard";
import { Dialog } from "@/studio/editor/ui";
import type { SharedProps } from "@/studio/types";

/** Format siap pakai. Ukurannya mengikuti rasio yang didukung editor. */
export const FORMATS = [
    {
        key: "tiktok",
        label: "Video TikTok",
        aspect: "9:16",
        hint: "Tegak 1080 × 1920",
    },
    {
        key: "reels",
        label: "Reels dan Story",
        aspect: "9:16",
        hint: "Instagram dan Facebook",
    },
    {
        key: "feed",
        label: "Feed kotak",
        aspect: "1:1",
        hint: "Kotak 1080 × 1080",
    },
    {
        key: "lebar",
        label: "Video lebar",
        aspect: "16:9",
        hint: "YouTube 1920 × 1080",
    },
] as const;

export type FormatKey = (typeof FORMATS)[number]["key"];

const NAV: {
    group: string;
    items: { href: string; label: string; icon: LucideIcon }[];
}[] = [
    {
        group: "Ruang kerja",
        items: [
            { href: "/studio", label: "Beranda", icon: House },
            { href: "/studio/proyek", label: "Proyek", icon: FolderOpen },
            { href: "/studio/tim-ai", label: "Skrip Tim AI", icon: ScrollText },
        ],
    },
    {
        group: "Integrasi",
        items: [
            { href: "/studio/claude", label: "Sambungkan Claude", icon: Plug },
        ],
    },
];

const ShellContext = createContext<{ openCreate: (f?: FormatKey) => void }>({
    openCreate: () => undefined,
});

/** Buka jendela Buat baru dari halaman mana pun di dalam kerangka Studio. */
export const useStudioShell = () => useContext(ShellContext);

/**
 * Gambar kecil tiap format, dipakai di beranda dan jendela Buat baru.
 * Dibuat dari elemen biasa supaya tajam di semua layar dan tanpa file gambar tambahan.
 */
export function FormatThumb({
    format,
    small,
}: {
    format: FormatKey | "skrip";
    small?: boolean;
}) {
    const frame =
        "relative overflow-hidden ring-1 ring-white/15 shadow-[0_14px_30px_-12px_rgba(0,0,0,0.9)] transition-transform duration-300 group-hover:scale-[1.06]";
    const bar = "block rounded-full";
    let body: ReactNode;
    if (format === "tiktok") {
        body = (
            <div
                className={`${frame} h-28 w-[63px] rounded-[10px] bg-[#0d1222]`}
            >
                <span className="absolute inset-0 bg-[radial-gradient(circle_at_28%_22%,rgba(45,226,230,0.45),transparent_58%),radial-gradient(circle_at_78%_72%,rgba(255,59,104,0.5),transparent_58%)]" />
                <span className="absolute right-1 bottom-6 flex flex-col gap-1">
                    <span className="h-2 w-2 rounded-full bg-white/80" />
                    <span className="h-2 w-2 rounded-full bg-white/60" />
                    <span className="h-2 w-2 rounded-full bg-white/60" />
                </span>
                <span className="absolute bottom-2 left-1.5 space-y-1">
                    <span className={`${bar} h-1 w-9 bg-white/85`} />
                    <span className={`${bar} h-1 w-6 bg-white/50`} />
                </span>
            </div>
        );
    } else if (format === "reels") {
        body = (
            <div
                className={`${frame} h-28 w-[63px] rounded-[10px] bg-linear-to-br from-[#6d3df5] via-[#c0398f] to-[#f59e3b]`}
            >
                <span className="absolute inset-x-1.5 top-1.5 flex gap-0.5">
                    <span className="h-0.5 flex-1 rounded bg-white" />
                    <span className="h-0.5 flex-1 rounded bg-white/45" />
                    <span className="h-0.5 flex-1 rounded bg-white/45" />
                </span>
                <span className="absolute top-3.5 left-1.5 flex items-center gap-1">
                    <span className="h-2.5 w-2.5 rounded-full bg-white/90 ring-1 ring-white/50" />
                    <span className={`${bar} h-1 w-6 bg-white/80`} />
                </span>
                <span className="absolute inset-x-1.5 bottom-2 h-3 rounded-full border border-white/60" />
            </div>
        );
    } else if (format === "feed") {
        body = (
            <div
                className={`${frame} h-24 w-24 rounded-[10px] bg-linear-to-br from-[#0f766e] to-[#064e3b]`}
            >
                <span className="absolute inset-0 bg-[radial-gradient(circle_at_50%_40%,rgba(255,255,255,0.22),transparent_60%)]" />
                <span className="absolute top-[22px] left-1/2 flex -translate-x-1/2 flex-col items-center">
                    <span className="h-2 w-4 rounded-t-sm bg-white/70" />
                    <span className="h-10 w-8 rounded-md bg-white/90" />
                </span>
                <span className="absolute right-1.5 bottom-1.5 rounded-full bg-brand px-1.5 py-px text-[7px] font-bold text-navy">
                    PROMO
                </span>
            </div>
        );
    } else if (format === "lebar") {
        body = (
            <div
                className={`${frame} h-[81px] w-36 rounded-[10px] bg-linear-to-br from-[#1d4ed8] to-[#0b1640]`}
            >
                <span className="absolute inset-0 bg-[radial-gradient(circle_at_70%_30%,rgba(125,211,252,0.35),transparent_60%)]" />
                <span className="absolute top-1/2 left-1/2 flex h-6 w-6 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full bg-white/90">
                    <span className="ml-0.5 h-0 w-0 border-y-4 border-l-[6px] border-y-transparent border-l-[#0b1640]" />
                </span>
                <span className="absolute inset-x-2 bottom-2 h-1 rounded-full bg-white/25">
                    <span className="block h-full w-2/5 rounded-full bg-brand" />
                </span>
            </div>
        );
    } else {
        body = (
            <div
                className={`${frame} h-28 w-[84px] rounded-[10px] bg-linear-to-b from-[#2a2410] to-[#14110a] p-2`}
            >
                <span className="flex items-center gap-1">
                    <Sparkles className="h-3 w-3 text-brand" />
                    <span className={`${bar} h-1 w-8 bg-brand/80`} />
                </span>
                <span className="mt-2 block space-y-1.5">
                    <span className={`${bar} h-1 w-full bg-white/45`} />
                    <span className={`${bar} h-1 w-4/5 bg-white/35`} />
                    <span className={`${bar} h-1 w-full bg-white/45`} />
                    <span className={`${bar} h-1 w-3/5 bg-white/35`} />
                </span>
                <span className="absolute inset-x-2 bottom-2 flex gap-1">
                    <span className="h-3 flex-1 rounded-sm bg-amber-500/50" />
                    <span className="h-3 flex-1 rounded-sm bg-sky-500/50" />
                    <span className="h-3 flex-1 rounded-sm bg-rose-500/50" />
                </span>
            </div>
        );
    }
    return small ? (
        <span className="flex h-[84px] items-center justify-center">
            <span className="origin-center scale-[0.72]">{body}</span>
        </span>
    ) : (
        body
    );
}

function CreateDialog({
    initial,
    onClose,
}: {
    initial: FormatKey;
    onClose: () => void;
}) {
    const [format, setFormat] = useState<FormatKey>(initial);
    const today = new Date().toLocaleDateString("id-ID", {
        day: "numeric",
        month: "short",
    });
    const pick = FORMATS.find((f) => f.key === format) ?? FORMATS[0];
    const form = useForm({ title: "", aspect: pick.aspect as string });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            title: d.title.trim() || `${pick.label} ${today}`,
            aspect: pick.aspect,
        }));
        form.post("/studio/proyek");
    };

    return (
        <Dialog
            label="Buat proyek baru"
            onClose={onClose}
            className="max-w-2xl"
        >
            <form onSubmit={submit}>
                <div className="flex items-start justify-between">
                    <div>
                        <h2 className="text-lg font-semibold tracking-tight">
                            Buat proyek baru
                        </h2>
                        <p className="mt-0.5 text-xs text-muted">
                            Pilih format. Ukuran kanvas dan timeline langsung
                            siap.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        className="-mt-1 -mr-1 flex h-8 w-8 items-center justify-center rounded-md text-muted hover:bg-panel-3 hover:text-white"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
                <div
                    role="radiogroup"
                    aria-label="Format"
                    className="mt-5 grid grid-cols-2 gap-2.5 sm:grid-cols-4"
                >
                    {FORMATS.map((f) => {
                        const on = f.key === format;
                        return (
                            <button
                                type="button"
                                role="radio"
                                aria-checked={on}
                                key={f.key}
                                onClick={() => setFormat(f.key)}
                                className={`group relative flex flex-col items-center rounded-xl border px-2 pt-2 pb-3 text-center transition-all ${on ? "border-brand bg-brand/[0.08] shadow-[0_0_0_3px_rgba(242,181,68,0.15)]" : "border-line-2 bg-panel-2 hover:border-white/25"}`}
                            >
                                <FormatThumb format={f.key} small />
                                <span className="mt-1 block text-[13px] font-semibold">
                                    {f.label}
                                </span>
                                <span className="mt-0.5 block text-[11px] text-muted tabular-nums">
                                    {f.aspect}
                                </span>
                                {on ? (
                                    <span className="absolute top-2 right-2 h-2 w-2 rounded-full bg-brand shadow-[0_0_8px_rgba(242,181,68,0.9)]" />
                                ) : null}
                            </button>
                        );
                    })}
                </div>
                <label className="mt-5 block">
                    <span className="mb-1.5 block text-xs font-medium text-muted">
                        Nama proyek
                    </span>
                    <input
                        autoFocus
                        value={form.data.title}
                        onChange={(e) => form.setData("title", e.target.value)}
                        placeholder={`${pick.label} ${today}`}
                        maxLength={120}
                        className="h-11 w-full rounded-lg border border-line-2 bg-panel-2 px-3.5 text-sm transition-colors outline-none placeholder:text-muted/70 focus:border-brand"
                    />
                </label>
                {form.errors.title ? (
                    <p role="alert" className="mt-2 text-xs text-red-300">
                        {form.errors.title}
                    </p>
                ) : null}
                <div className="mt-6 flex items-center justify-between gap-3 border-t border-line pt-5">
                    <Link
                        href="/studio/tim-ai"
                        className="inline-flex items-center gap-1.5 text-xs font-medium text-muted hover:text-brand"
                    >
                        <Sparkles className="h-3.5 w-3.5 text-brand" /> Mulai
                        dari skrip Tim AI
                    </Link>
                    <div className="flex gap-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="h-10 rounded-lg px-4 text-sm text-muted hover:bg-panel-3 hover:text-white"
                        >
                            Batal
                        </button>
                        <button
                            disabled={form.processing}
                            className="inline-flex h-10 items-center gap-2 rounded-lg bg-brand px-5 text-sm font-semibold text-navy shadow-[0_8px_24px_-10px_rgba(242,181,68,0.8)] transition-colors hover:bg-brand-hover disabled:opacity-60"
                        >
                            <Plus className="h-4 w-4" /> Buat dan buka
                        </button>
                    </div>
                </div>
            </form>
        </Dialog>
    );
}

const kbd =
    "rounded border border-line-2 bg-panel-2 px-1.5 py-px font-sans text-[10px] text-muted";

/**
 * Kerangka halaman Studio: menu samping, bilah atas, judul halaman, dan pencarian Ctrl+K.
 * Editor proyek memakai tata letak layar penuh sendiri, tidak memakai kerangka ini.
 */
export default function StudioShell({
    title,
    subtitle,
    actions,
    heading = true,
    commands = [],
    children,
}: {
    title: string;
    subtitle?: string;
    actions?: ReactNode;
    /** Matikan bila halaman punya judul besar sendiri, seperti beranda. */
    heading?: boolean;
    /** Perintah tambahan dari halaman untuk pencarian Ctrl+K, misalnya membuka proyek. */
    commands?: Command[];
    children: ReactNode;
}) {
    const { auth } = usePage<SharedProps>().props;
    const url = usePage().url.split("?")[0];
    const [create, setCreate] = useState<FormatKey | null>(null);
    const [search, setSearch] = useState(false);
    const name = auth.user?.name ?? "";
    const home = auth.user?.home ?? "/";
    const initials =
        name
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((w) => w[0]?.toUpperCase())
            .join("") || "J";
    const roleLabel =
        auth.user?.role === "owner"
            ? "Owner"
            : auth.user?.role === "administrator"
              ? "Administrator"
              : "Tim konten";

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (
                (e.ctrlKey || e.metaKey) &&
                e.key.toLowerCase() === "k" &&
                !document.querySelector('[role="dialog"]')
            ) {
                e.preventDefault();
                setSearch(true);
            }
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, []);

    const all: Command[] = search
        ? [
              ...FORMATS.map((f) => ({
                  id: `buat-${f.key}`,
                  group: "Buat baru",
                  label: `Buat ${f.label}`,
                  hint: f.aspect,
                  icon: Plus,
                  keywords: "proyek baru",
                  run: () => setCreate(f.key),
              })),
              ...commands,
              ...NAV.flatMap((g) => g.items).map((n) => ({
                  id: `ke-${n.href}`,
                  group: "Halaman",
                  label: n.label,
                  icon: n.icon,
                  run: () => router.visit(n.href),
              })),
              {
                  id: "dasbor",
                  group: "Halaman",
                  label: "Kembali ke dasbor CRM",
                  icon: LayoutDashboard,
                  keywords: "crm",
                  run: () => window.location.assign(home),
              },
          ]
        : [];

    const navLink = (href: string, label: string, Icon: LucideIcon) => {
        const active =
            href === "/studio" ? url === "/studio" : url.startsWith(href);
        return (
            <Link
                key={href}
                href={href}
                title={label}
                aria-current={active ? "page" : undefined}
                className={`group relative flex h-9 items-center justify-center gap-3 rounded-lg text-[13px] transition-colors xl:justify-start xl:px-3 ${active ? "bg-white/[0.07] font-medium text-white shadow-[inset_0_1px_0_rgba(255,255,255,0.05)]" : "text-muted hover:bg-white/[0.04] hover:text-white"}`}
            >
                {active ? (
                    <span className="absolute top-2 bottom-2 -left-3 w-[3px] rounded-r bg-brand" />
                ) : null}
                <Icon
                    className={`h-4 w-4 shrink-0 ${active ? "text-brand" : "text-muted group-hover:text-white"}`}
                />
                <span className="hidden truncate xl:inline">{label}</span>
            </Link>
        );
    };

    return (
        <ShellContext.Provider
            value={{ openCreate: (f) => setCreate(f ?? "tiktok") }}
        >
            <div className="flex h-full bg-ink">
                <aside className="flex w-[68px] shrink-0 flex-col border-r border-white/[0.06] bg-[#0d1119] xl:w-64">
                    <Link
                        href="/studio"
                        className="flex h-16 items-center gap-3 px-4 xl:px-5"
                    >
                        <img
                            src="/icons/studio-editor-icon.svg"
                            alt="Logo Studio Editor AI"
                            className="h-9 w-9 shrink-0 rounded-[10px] shadow-[0_8px_22px_-8px_rgba(242,181,68,0.55)] ring-1 ring-brand/40"
                        />
                        <span className="hidden leading-tight xl:block">
                            <span className="block text-[14px] font-semibold tracking-tight">
                                Studio Editor AI
                            </span>
                            <span className="block text-[11px] text-muted">
                                Junso Creative
                            </span>
                        </span>
                    </Link>

                    <div className="px-3">
                        <button
                            type="button"
                            onClick={() => setSearch(true)}
                            title="Cari, Ctrl+K"
                            className="flex h-9 w-full items-center justify-center gap-2.5 rounded-lg border border-white/[0.07] bg-white/[0.03] text-[13px] text-muted transition-colors hover:border-white/15 hover:text-white xl:justify-start xl:px-3"
                        >
                            <Search className="h-4 w-4 shrink-0" />
                            <span className="hidden flex-1 text-left xl:inline">
                                Cari
                            </span>
                            <kbd className={`${kbd} hidden xl:inline`}>
                                Ctrl K
                            </kbd>
                        </button>
                    </div>

                    <nav aria-label="Menu Studio" className="mt-5 px-3">
                        {NAV.map((g) => (
                            <div key={g.group} className="mb-5">
                                <p className="mb-1.5 hidden px-3 text-[10px] font-semibold tracking-[0.08em] text-muted/70 uppercase xl:block">
                                    {g.group}
                                </p>
                                <div className="space-y-0.5">
                                    {g.items.map((n) =>
                                        navLink(n.href, n.label, n.icon),
                                    )}
                                </div>
                            </div>
                        ))}
                    </nav>

                    <div className="mt-auto p-3">
                        <div className="mb-3 hidden rounded-xl border border-white/[0.06] bg-linear-to-b from-white/[0.04] to-transparent p-3.5 xl:block">
                            <MonitorSmartphone className="h-4 w-4 text-brand" />
                            <p className="mt-2 text-xs font-medium">
                                Edit paling lancar di laptop
                            </p>
                            <p className="mt-0.5 text-[11px] leading-relaxed text-muted">
                                Pakai Chrome atau Edge terbaru. File video
                                tersimpan di laptop ini.
                            </p>
                        </div>
                        <div className="flex items-center justify-center gap-2.5 rounded-xl xl:justify-start xl:border xl:border-white/[0.06] xl:p-2">
                            <span
                                title={name}
                                className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-linear-to-br from-[#1b2559] to-navy text-[11px] font-bold text-brand ring-1 ring-white/10"
                            >
                                {initials}
                            </span>
                            <span className="hidden min-w-0 flex-1 leading-tight xl:block">
                                <span className="block truncate text-[13px] font-medium">
                                    {name}
                                </span>
                                <span className="block text-[11px] text-muted">
                                    {roleLabel}
                                </span>
                            </span>
                        </div>
                        {/* Dasbor CRM dibuka ulang penuh: Studio punya tampilan dan file sendiri supaya CRM tetap ringan. */}
                        <a
                            href={home}
                            title="Kembali ke dasbor CRM"
                            className="mt-2 flex h-9 items-center justify-center gap-2.5 rounded-lg text-[13px] text-muted transition-colors hover:bg-white/[0.04] hover:text-white xl:justify-start xl:px-3"
                        >
                            <LayoutDashboard className="h-4 w-4 shrink-0" />
                            <span className="hidden xl:inline">
                                Kembali ke dasbor
                            </span>
                        </a>
                    </div>
                </aside>

                <div className="relative flex min-w-0 flex-1 flex-col">
                    <header className="relative z-10 flex h-14 shrink-0 items-center gap-3 border-b border-white/[0.06] px-6 lg:px-10">
                        <nav
                            aria-label="Lokasi"
                            className="flex min-w-0 items-center gap-1.5 text-[13px]"
                        >
                            <Link
                                href="/studio"
                                className="text-muted hover:text-white"
                            >
                                Studio
                            </Link>
                            <ChevronRight className="h-3.5 w-3.5 shrink-0 text-muted/60" />
                            <span className="truncate font-medium">
                                {title}
                            </span>
                        </nav>
                        <div className="ml-auto flex shrink-0 items-center gap-2">
                            <button
                                type="button"
                                onClick={() => setSearch(true)}
                                aria-label="Cari"
                                className="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-white/[0.05] hover:text-white xl:hidden"
                            >
                                <Search className="h-4 w-4" />
                            </button>
                            <button
                                onClick={() => setCreate("tiktok")}
                                className="inline-flex h-9 items-center gap-2 rounded-lg bg-brand px-4 text-[13px] font-semibold text-navy shadow-[0_8px_24px_-10px_rgba(242,181,68,0.8),inset_0_1px_0_rgba(255,255,255,0.35)] transition-colors hover:bg-brand-hover"
                            >
                                <Plus className="h-4 w-4" /> Buat baru
                            </button>
                        </div>
                    </header>
                    <main className="relative min-h-0 flex-1 overflow-y-auto">
                        <span
                            aria-hidden
                            className="pointer-events-none absolute inset-x-0 top-0 h-80 bg-[radial-gradient(ellipse_60%_100%_at_50%_0%,rgba(76,94,190,0.10),transparent)]"
                        />
                        <div className="studio-masuk relative mx-auto w-full max-w-[1600px] px-6 pt-8 pb-20 lg:px-10">
                            {heading ? (
                                <div className="mb-8 flex flex-wrap items-end justify-between gap-4">
                                    <div className="min-w-0">
                                        <h1 className="text-[19px] leading-tight font-semibold tracking-[-0.02em] sm:text-[21px]">
                                            {title}
                                        </h1>
                                        {subtitle ? (
                                            <p className="mt-1 text-sm text-muted">
                                                {subtitle}
                                            </p>
                                        ) : null}
                                    </div>
                                    {actions ? (
                                        <div className="flex shrink-0 items-center gap-2">
                                            {actions}
                                        </div>
                                    ) : null}
                                </div>
                            ) : null}
                            {children}
                        </div>
                    </main>
                </div>
            </div>
            {create ? (
                <CreateDialog
                    initial={create}
                    onClose={() => setCreate(null)}
                />
            ) : null}
            {search ? (
                <CommandPalette
                    commands={all}
                    onClose={() => setSearch(false)}
                />
            ) : null}
            <ClaudeGate />
            <DeviceGuard home={home} />
        </ShellContext.Provider>
    );
}
