import { Link, router, usePage } from "@inertiajs/react";
import { PULSE_ACTIVITY_EVENT } from "@/hooks/use-realtime-pulse";
import {
    Boxes,
    ClipboardCheck,
    Handshake,
    KeyRound,
    Loader2,
    MessagesSquare,
    Radio,
    Send,
    ShieldCheck,
    ShoppingBag,
    Sparkles,
    Video,
    Wifi,
    X,
    type LucideIcon,
} from "lucide-react";
import { useCallback, useEffect, useRef, useState } from "react";
import { openAssistantPanel } from "@/components/assistant-blocks";
import { useModalBehavior } from "@/hooks/use-modal-behavior";
import type { ActivityFeedData, PermissionCode, SharedProps } from "@/types";

/* ------------------------------------------------------------------ */
/* Izin ubah data                                                      */
/* ------------------------------------------------------------------ */

const REQUEST_EVENT = "junso:request-access";

/** Buka dialog "Minta akses" dari halaman mana pun. */
export function requestAccess(permission: PermissionCode) {
    window.dispatchEvent(
        new CustomEvent(REQUEST_EVENT, { detail: { permission } }),
    );
}

/**
 * `can(p)` = punya izin ubah data. `guard(p, fn)` menjalankan fn bila punya
 * izin, bila tidak membuka dialog "Minta akses".
 */
export function useAccess() {
    const { props } = usePage<SharedProps>();
    const granted = props.auth.user?.permissions ?? [];
    const can = (p: PermissionCode) => granted.includes(p);
    const guard = (p: PermissionCode, fn: () => void) =>
        can(p) ? fn() : requestAccess(p);

    return { can, guard };
}

function readXsrf(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : "";
}

/** Dialog minta akses: dipicu tombol tanpa izin atau penolakan dari server. */
export function AccessRequestDialog() {
    const { props } = usePage<SharedProps>();
    const options = props.auth.user?.permission_options ?? [];
    const [permission, setPermission] = useState<PermissionCode | null>(null);
    const [reason, setReason] = useState("");
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    const open = useCallback((p: PermissionCode) => {
        setPermission(p);
        setReason("");
        setDone(null);
        setError(null);
    }, []);

    useEffect(() => {
        const onEvent = (e: Event) =>
            open(
                (e as CustomEvent<{ permission: PermissionCode }>).detail
                    .permission,
            );
        window.addEventListener(REQUEST_EVENT, onEvent);
        return () => window.removeEventListener(REQUEST_EVENT, onEvent);
    }, [open]);

    // Server menolak perubahan karena belum punya izin → tawarkan minta akses.
    const required = props.flash.access_required ?? null;
    useEffect(() => {
        if (required) open(required);
    }, [required, open]);

    const closeDialog = useCallback(() => setPermission(null), []);
    useModalBehavior(permission !== null, closeDialog);

    if (permission === null) return null;
    const option = options.find((o) => o.value === permission);

    const submit = async () => {
        setBusy(true);
        setError(null);
        try {
            const res = await fetch("/access-requests", {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/json",
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                    "X-XSRF-TOKEN": readXsrf(),
                },
                body: JSON.stringify({ permission, reason }),
            });
            const data = await res.json().catch(() => null);
            if (!res.ok) {
                setError(
                    data?.message ??
                        (res.status === 429
                            ? "Terlalu sering. Tunggu sebentar."
                            : "Permintaan gagal dikirim."),
                );
                return;
            }
            setDone(data?.message ?? "Permintaan terkirim.");
        } catch {
            setError("Koneksi terputus. Coba lagi.");
        } finally {
            setBusy(false);
        }
    };

    return (
        <div
            className="fixed inset-0 z-[70] flex items-end justify-center bg-slate-950/40 p-4 sm:items-center"
            role="dialog"
            aria-modal="true"
            aria-label="Minta akses"
            onClick={(e) => e.target === e.currentTarget && setPermission(null)}
        >
            <div className="max-h-[90dvh] w-full max-w-md overflow-y-auto rounded-[12px] border border-border-subtle bg-surface p-5 shadow-xl">
                <div className="flex items-start gap-3">
                    <KeyRound className="mt-0.5 h-5 w-5 shrink-0 text-navy" />
                    <div className="min-w-0 flex-1">
                        <p className="text-[15px] font-semibold text-text-primary">
                            {done
                                ? "Permintaan terkirim"
                                : "Perlu izin dari Administrator"}
                        </p>
                        <p className="mt-1 text-[13px] leading-relaxed text-text-muted">
                            {done ??
                                `Anda bisa melihat data ini, tetapi untuk mengubahnya perlu izin "${option?.label ?? permission}".`}
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={() => setPermission(null)}
                        aria-label="Tutup"
                        className="inline-flex h-8 w-8 items-center justify-center rounded-lg text-text-muted transition-colors duration-150 hover:bg-surface-muted"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>

                {!done && (
                    <>
                        {option?.description && (
                            <p className="mt-3 rounded-lg bg-surface-muted/70 px-3 py-2 text-xs text-text-muted">
                                Izin ini mencakup: {option.description}
                            </p>
                        )}
                        <label className="mt-3 block">
                            <span className="mb-1 block text-xs font-medium text-text-muted">
                                Alasan (opsional)
                            </span>
                            <textarea
                                value={reason}
                                onChange={(e) => setReason(e.target.value)}
                                rows={2}
                                maxLength={500}
                                placeholder="Contoh: perlu update harga promo akhir bulan."
                                className="w-full rounded-lg border border-border-subtle bg-surface px-3 py-2 text-[13px] focus:border-navy focus:outline-none"
                            />
                        </label>
                        {error && (
                            <p className="mt-2 text-xs text-red-700">{error}</p>
                        )}
                        <p className="mt-2 text-[11px] text-text-muted">
                            Bisa juga lewat chat asisten: ketik “minta akses …”.
                        </p>
                    </>
                )}

                <div className="mt-4 flex justify-end gap-2">
                    <button
                        type="button"
                        onClick={() => setPermission(null)}
                        className="h-9 rounded-lg px-3.5 text-[13px] font-medium text-text-muted hover:bg-surface-muted"
                    >
                        {done ? "Tutup" : "Batal"}
                    </button>
                    {!done && (
                        <button
                            type="button"
                            onClick={() => void submit()}
                            disabled={busy}
                            className="inline-flex h-9 items-center gap-1.5 rounded-lg bg-navy px-3.5 text-[13px] font-medium text-white hover:bg-navy-hover disabled:opacity-50"
                        >
                            {busy ? (
                                <Loader2 className="h-4 w-4 animate-spin" />
                            ) : (
                                <ShieldCheck className="h-4 w-4" />
                            )}
                            Minta akses ke Admin
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}

/* ------------------------------------------------------------------ */
/* Notifikasi perubahan data                                           */
/* ------------------------------------------------------------------ */

const POLL_MS = 45_000;

/** Daftar perubahan + jumlah belum dibaca, diperbarui berkala. */
export function useActivityFeed(initial: ActivityFeedData | undefined) {
    const [feed, setFeed] = useState<ActivityFeedData>(
        initial ?? { unread: 0, items: [] },
    );
    const [toast, setToast] = useState<
        ActivityFeedData["items"][number] | null
    >(null);
    const lastTop = useRef<number>(initial?.items[0]?.id ?? 0);

    // Props baru dari navigasi Inertia.
    useEffect(() => {
        if (initial) setFeed(initial);
    }, [initial]);

    const apply = useCallback((next: ActivityFeedData) => {
        const top = next.items[0];
        if (top && top.id > lastTop.current && top.unread) {
            setToast(top);
            window.setTimeout(() => setToast(null), 6000);
        }
        lastTop.current = Math.max(lastTop.current, top?.id ?? 0);
        setFeed(next);
    }, []);

    useEffect(() => {
        const tick = () => {
            if (document.visibilityState !== "visible") return;
            fetch("/activity", {
                credentials: "same-origin",
                headers: { Accept: "application/json" },
            })
                .then((r) => (r.ok ? r.json() : null))
                .then((d: ActivityFeedData | null) => d && apply(d))
                .catch(() => undefined);
        };
        const onPulse = () => tick();
        window.addEventListener(PULSE_ACTIVITY_EVENT, onPulse);
        const id = window.setInterval(tick, POLL_MS);
        return () => {
            window.removeEventListener(PULSE_ACTIVITY_EVENT, onPulse);
            window.clearInterval(id);
        };
    }, [apply]);

    const markRead = useCallback(() => {
        setFeed((f) =>
            f.unread === 0
                ? f
                : {
                      unread: 0,
                      items: f.items.map((i) => ({ ...i, unread: false })),
                  },
        );
        fetch("/activity/read", {
            method: "POST",
            credentials: "same-origin",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
                "X-XSRF-TOKEN": readXsrf(),
            },
        }).catch(() => undefined);
    }, []);

    return { feed, markRead, toast, dismissToast: () => setToast(null) };
}

function timeAgo(iso: string | null): string {
    if (!iso) return "";
    const diff = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000);
    if (diff < 60) return "baru saja";
    if (diff < 3600) return `${Math.floor(diff / 60)} mnt lalu`;
    if (diff < 86400) return `${Math.floor(diff / 3600)} jam lalu`;
    return new Date(iso).toLocaleDateString("id-ID", {
        day: "numeric",
        month: "short",
    });
}

/** Bagian "Perubahan terbaru" di dropdown lonceng. */
export function ActivityFeedList({
    feed,
    onNavigate,
}: {
    feed: ActivityFeedData;
    onNavigate: () => void;
}) {
    return (
        <div className="mt-2 border-t border-border-subtle pt-2">
            <p className="px-2 pb-1 text-[11px] font-semibold text-text-muted">
                Perubahan terbaru
            </p>
            {feed.items.length === 0 ? (
                <p className="px-2 py-3 text-center text-xs text-text-muted">
                    Belum ada perubahan data.
                </p>
            ) : (
                <ul className="max-h-80 space-y-0.5 overflow-y-auto">
                    {feed.items.map((item) => {
                        const action = item.action ?? "";
                        const isAssistantRoomNotif = action.startsWith(
                            "not.assistant.",
                        );
                        const isAssistantLive =
                            action === "not.assistant.live_start" ||
                            action === "not.assistant.live_end";
                        const isAssistantVideo =
                            action === "not.assistant.content" ||
                            action === "not.assistant.video_draft";
                        const isBriefingNotif =
                            item.link === "#open-assistant-briefing" ||
                            item.module === "Asisten AI" ||
                            isAssistantRoomNotif;
                        const moduleLabel = isAssistantLive
                            ? "LIVE"
                            : isAssistantVideo
                              ? "Konten Video"
                              : isAssistantRoomNotif
                                ? "Asisten Junso"
                                : item.module;
                        const body = (
                            <>
                                {isAssistantLive ? (
                                    <span className="mt-0.5 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-lg bg-rose-600 text-white shadow-2xs">
                                        <Radio className="h-3.5 w-3.5" />
                                    </span>
                                ) : isAssistantVideo ? (
                                    <span className="mt-0.5 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-lg bg-navy text-sky-200 shadow-2xs">
                                        <Video className="h-3.5 w-3.5" />
                                    </span>
                                ) : isBriefingNotif ? (
                                    <span className="mt-0.5 inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-lg bg-navy text-amber-300 shadow-2xs">
                                        <Sparkles className="h-3.5 w-3.5" />
                                    </span>
                                ) : (
                                    <ModuleIcon module={item.module} unread={item.unread} size="sm" />
                                )}
                                <span className="min-w-0 flex-1">
                                    <span className="block text-[12px] leading-snug text-text-primary">
                                        <strong className="font-semibold">
                                            {isBriefingNotif
                                                ? "Asisten Junso"
                                                : item.actor}
                                        </strong>{" "}
                                        <span className="text-text-muted">
                                            · {moduleLabel}
                                        </span>
                                    </span>
                                    <span className="mt-0.5 block text-[12px] leading-snug text-text-primary">
                                        {item.message}
                                    </span>
                                    <span className="mt-0.5 block text-[11px] text-text-muted">
                                        {timeAgo(item.created_at)}
                                    </span>
                                </span>
                            </>
                        );
                        const cls = `flex w-full gap-2.5 rounded-xl px-2.5 py-2 text-left transition-colors ${item.unread ? "bg-navy/[0.045]" : ""}`;
                        return (
                            <li key={item.id}>
                                {item.link === "#open-assistant-briefing" ? (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            onNavigate();
                                            openAssistantPanel({
                                                expand: true,
                                                openLatestBriefing: true,
                                            });
                                        }}
                                        className={`${cls} hover:bg-indigo-50/70`}
                                    >
                                        {body}
                                    </button>
                                ) : item.link ? (
                                    <Link
                                        href={item.link}
                                        onClick={onNavigate}
                                        className={`${cls} hover:bg-surface-muted`}
                                    >
                                        {body}
                                    </Link>
                                ) : (
                                    <div className={cls}>{body}</div>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}

/** Ikon lonceng per jenis kabar, agar posting, LIVE, dan affiliate mudah dibedakan. */
const MODULE_ICONS: Record<string, { icon: LucideIcon; tone: string }> = {
    LIVE: { icon: Radio, tone: "bg-rose-50 text-rose-700" },
    "Posting Konten": { icon: Send, tone: "bg-indigo-50 text-navy" },
    Affiliate: { icon: Handshake, tone: "bg-indigo-50 text-navy" },
    "QC Pesanan": { icon: ClipboardCheck, tone: "bg-amber-50 text-amber-700" },
    "Grup WA": { icon: MessagesSquare, tone: "bg-surface-muted text-navy" },
    Stok: { icon: Boxes, tone: "bg-amber-50 text-amber-700" },
    Pesanan: { icon: ShoppingBag, tone: "bg-indigo-50 text-navy" },
    "Koneksi API": { icon: Wifi, tone: "bg-surface-muted text-text-secondary" },
    "Koneksi Toko": { icon: Wifi, tone: "bg-surface-muted text-text-secondary" },
};

function ModuleIcon({ module, unread, size }: { module: string; unread: boolean; size: "sm" | "md" }) {
    const found = MODULE_ICONS[module];
    if (!found) {
        return size === "sm" ? (
            <span className={`mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full ${unread ? "bg-accent" : "bg-transparent"}`} />
        ) : (
            <span className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-accent" />
        );
    }
    const Icon = found.icon;
    return (
        <span
            aria-hidden
            className={`relative mt-0.5 inline-flex shrink-0 items-center justify-center ${size === "sm" ? "h-6 w-6 rounded-lg" : "h-7 w-7 rounded-xl"} ${found.tone}`}
        >
            <Icon className="h-3.5 w-3.5" />
            {unread && <span className="absolute -top-0.5 -right-0.5 h-2 w-2 rounded-full bg-accent ring-2 ring-surface" />}
        </span>
    );
}

/** Notifikasi kecil saat ada perubahan baru masuk. */
export function ActivityToast({
    item,
    onClose,
    stacked = false,
}: {
    item: ActivityFeedData["items"][number] | null;
    onClose: () => void;
    stacked?: boolean;
}) {
    if (!item) return null;
    const action = item.action ?? "";
    const isAssistantRoomNotif = action.startsWith("not.assistant.");
    const isAssistantLive =
        action === "not.assistant.live_start" ||
        action === "not.assistant.live_end";
    const isAssistantVideo =
        action === "not.assistant.content" ||
        action === "not.assistant.video_draft";
    const isBriefing =
        item.link === "#open-assistant-briefing" ||
        item.module === "Asisten AI" ||
        isAssistantRoomNotif;
    const moduleLabel = isAssistantLive
        ? "LIVE"
        : isAssistantVideo
          ? "Konten Video"
          : isAssistantRoomNotif
            ? "Asisten Junso"
            : item.module;
    return (
        <div
            role="status"
            className={`animate-fade-up w-full rounded-[10px] border p-3.5 shadow-xl ${
                stacked
                    ? ""
                    : "fixed top-16 right-3 z-[65] w-[min(380px,calc(100vw-1.5rem))]"
            } ${
                isBriefing
                    ? "border-navy/25 bg-navy text-white"
                    : "border-border-subtle bg-surface text-text-primary"
            }`}
        >
            <div className="flex items-start gap-2.5">
                {isAssistantLive ? (
                    <span className="mt-0.5 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-xl bg-rose-500 text-white ring-1 ring-white/25">
                        <Radio className="h-3.5 w-3.5" />
                    </span>
                ) : isAssistantVideo ? (
                    <span className="mt-0.5 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-xl bg-white/15 text-sky-200 ring-1 ring-white/20">
                        <Video className="h-3.5 w-3.5" />
                    </span>
                ) : isBriefing ? (
                    <span className="mt-0.5 inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-xl bg-white/15 text-amber-300 ring-1 ring-white/20">
                        <Sparkles className="h-3.5 w-3.5" />
                    </span>
                ) : (
                    <ModuleIcon module={item.module} unread size="md" />
                )}
                <button
                    type="button"
                    onClick={() => {
                        onClose();
                        if (item.link === "#open-assistant-briefing") {
                            openAssistantPanel({
                                expand: true,
                                openLatestBriefing: true,
                            });
                        } else if (item.link) {
                            router.visit(item.link);
                        }
                    }}
                    className="min-w-0 flex-1 text-left"
                >
                    <p
                        className={`text-[12px] font-semibold ${isBriefing ? "text-white" : "text-text-primary"}`}
                    >
                        {isBriefing ? "Asisten Junso" : item.actor} ·{" "}
                        {moduleLabel}
                    </p>
                    <p
                        className={`mt-0.5 text-[12px] leading-snug ${isBriefing ? "text-white/90" : "text-text-primary"}`}
                    >
                        {item.message}
                    </p>
                    {isBriefing && (
                        <span className="mt-1.5 inline-block text-[11px] font-semibold text-amber-300">
                            {isAssistantRoomNotif
                                ? "Klik untuk buka di Asisten Junso →"
                                : "Klik untuk buka laporan lengkap →"}
                        </span>
                    )}
                </button>
                <button
                    type="button"
                    onClick={onClose}
                    aria-label="Tutup notifikasi"
                    className={`h-6 w-6 shrink-0 rounded-lg transition-colors ${
                        isBriefing
                            ? "text-white/75 hover:bg-white/15 hover:text-white"
                            : "text-text-muted hover:bg-surface-muted"
                    }`}
                >
                    <X className="mx-auto h-3.5 w-3.5" />
                </button>
            </div>
        </div>
    );
}
