import { router, usePage } from "@inertiajs/react";
import {
    BookOpen,
    ChevronLeft,
    ChevronRight,
    CircleHelp,
    Compass,
    MousePointerClick,
    X,
} from "lucide-react";
import {
    useCallback,
    useEffect,
    useLayoutEffect,
    useMemo,
    useRef,
    useState,
} from "react";
import { createPortal } from "react-dom";
import { GuideCenter, type GuideTab } from "@/components/guide-center";
import { OPEN_NOT_GUIDE_EVENT } from "@/components/not/not-onboarding";
import {
    commonSteps,
    findTour,
    type TourRole,
    type TourStep,
} from "@/lib/page-tours";
import { LATEST_RELEASE, releaseItemsFor } from "@/lib/release-notes";
import type { SharedProps } from "@/types";

/**
 * Tombol "Panduan" di bilah atas dan panduan langkah demi langkah.
 *
 * Panduan menyorot elemen asli di halaman: layar diredupkan, elemen yang
 * dibahas dilubangi dan diberi bingkai, halaman digulir ke elemen itu, dan
 * langkah tertentu menunggu pengguna menekan elemen yang disorot.
 */

type RunStep = TourStep & { el?: HTMLElement };

const PAD = 8;
const SEEN_PREFIX = "junso-tour-seen:";
const COMMON_DONE = "junso-tour-common-done";
/** Tur halaman yang diminta dari Pusat Panduan, dijalankan setelah halamannya terbuka. */
const TOUR_AUTOSTART = "junso-tour-autostart";

// Penjelasan otomatis dicek sekali per pemuatan halaman. Server mencatatnya, jadi login berikutnya tidak membuka lagi.
let autoGuideChecked = false;

function readXsrf(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : "";
}

function markGuideSeen(body: { welcome?: boolean; release?: string }): void {
    void fetch("/guide/seen", {
        method: "POST",
        credentials: "same-origin",
        headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            "X-XSRF-TOKEN": readXsrf(),
        },
        body: JSON.stringify(body),
    }).catch(() => {});
}

function session(): Storage | null {
    try {
        return window.sessionStorage;
    } catch {
        return null;
    }
}

function storage(): Storage | null {
    try {
        return window.localStorage;
    } catch {
        return null;
    }
}

function textOf(el: Element): string {
    return (
        el.textContent ??
        el.getAttribute("aria-label") ??
        el.getAttribute("title") ??
        ""
    )
        .replace(/\s+/g, " ")
        .trim();
}

function isVisible(el: Element): boolean {
    const r = el.getBoundingClientRect();
    if (r.width < 2 || r.height < 2) return false;
    const style = window.getComputedStyle(el);
    return (
        style.visibility !== "hidden" &&
        style.display !== "none" &&
        !el.closest('[aria-hidden="true"]')
    );
}

function findTarget(step: RunStep): HTMLElement | null {
    if (step.el && step.el.isConnected && isVisible(step.el)) return step.el;
    const scopeEl = step.scope ? document.querySelector(step.scope) : null;
    const scopes: ParentNode[] = scopeEl
        ? [scopeEl]
        : step.scope
          ? []
          : [document];
    for (const scope of scopes) {
        if (step.selector) {
            const hit = Array.from(
                scope.querySelectorAll<HTMLElement>(step.selector),
            ).find(isVisible);
            if (hit) return hit;
        }
        if (step.text) {
            const want = step.text.toLowerCase();
            const candidates = Array.from(
                scope.querySelectorAll<HTMLElement>(
                    'button, a, [role="tab"], h1, h2, h3, label, summary',
                ),
            ).filter(
                (el) =>
                    isVisible(el) && textOf(el).toLowerCase().includes(want),
            );
            candidates.sort((a, b) => {
                const exactA = textOf(a).toLowerCase() === want ? 0 : 1;
                const exactB = textOf(b).toLowerCase() === want ? 0 : 1;
                return exactA - exactB || textOf(a).length - textOf(b).length;
            });
            if (candidates[0]) return candidates[0];
        }
    }
    return null;
}

/** Langkah otomatis dari isi halaman: tombol aksi, tab, dan kartu beserta keterangannya. */
function autoSteps(curated: RunStep[]): RunStep[] {
    const main = document.querySelector("main");
    if (!main) return [];
    const steps: RunStep[] = [];
    const curatedEls = curated
        .map(findTarget)
        .filter((el): el is HTMLElement => el !== null);
    const covered = (el: Element) =>
        curatedEls.some((c) => c === el || el.contains(c) || c.contains(el));

    const actions = main.querySelector<HTMLElement>(".junso-page-actions");
    if (actions && isVisible(actions) && !covered(actions)) {
        const labels = Array.from(actions.querySelectorAll("button, a"))
            .map(textOf)
            .filter((t) => t.length > 1)
            .slice(0, 5);
        if (labels.length > 0) {
            steps.push({
                el: actions,
                title: "Tombol utama halaman ini",
                body: `Aksi yang paling sering dipakai: ${labels.join(", ")}.`,
            });
        }
    }

    const tablist = main.querySelector<HTMLElement>('[role="tablist"]');
    if (tablist && isVisible(tablist) && !covered(tablist)) {
        const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'))
            .map(textOf)
            .filter(Boolean);
        if (tabs.length > 1) {
            steps.push({
                el: tablist,
                title: "Bagian di halaman ini",
                body: `Klik tab untuk pindah bagian: ${tabs.slice(0, 8).join(", ")}.`,
            });
        }
    }

    const headings = Array.from(
        main.querySelectorAll<HTMLElement>("section h2, h2"),
    );
    const seen = new Set<Element>();
    for (const h2 of headings) {
        if (steps.length >= 10) break;
        const card = h2.closest<HTMLElement>("section") ?? h2.parentElement;
        if (!card || seen.has(card) || !isVisible(card) || covered(card))
            continue;
        seen.add(card);
        const title = textOf(h2);
        if (!title) continue;
        const sub =
            h2.nextElementSibling?.tagName === "P"
                ? textOf(h2.nextElementSibling)
                : "";
        // Kartu yang lebih tinggi dari layar: sorot bagian judulnya saja supaya tetap jelas.
        const tall =
            card.getBoundingClientRect().height > window.innerHeight * 0.6;
        const headerRow = h2.parentElement?.parentElement;
        steps.push({
            el: tall
                ? headerRow && card.contains(headerRow) && headerRow !== card
                    ? headerRow
                    : h2
                : card,
            title,
            body:
                sub ||
                `Bagian ${title}. Baca isinya, lalu pakai tombol di dalamnya bila perlu tindakan.${tall ? " Gulir ke bawah untuk melihat seluruh isinya." : ""}`,
        });
    }

    return steps;
}

function pageIntro(role: TourRole, path: string): RunStep {
    const tour = findTour(path);
    const header = document.querySelector(".junso-page-header");
    const h1 = document.querySelector("main h1");
    const description = header?.querySelector("h1 + p");
    const name = tour?.name ?? (h1 ? textOf(h1) : "Halaman ini");
    const body =
        tour?.intro[role] ??
        tour?.intro.default ??
        (description
            ? textOf(description)
            : "Panduan singkat bagian penting di halaman ini.");

    return { title: `Panduan: ${name}`, body };
}

export function PageTourButton() {
    const { props, url } = usePage<SharedProps>();
    const user = props.auth?.user;
    const role = (user?.role ?? "karyawan") as TourRole;
    const path = url.split("?")[0];
    const guide = user?.guide;
    const [guideTab, setGuideTab] = useState<GuideTab | null>(null);
    const [guideWelcome, setGuideWelcome] = useState(false);
    const [releaseUnseen, setReleaseUnseen] = useState(
        Boolean(
            guide &&
            LATEST_RELEASE &&
            guide.release_seen !== LATEST_RELEASE.version,
        ),
    );
    const [menuOpen, setMenuOpen] = useState(false);
    const [steps, setSteps] = useState<RunStep[] | null>(null);
    const [seen, setSeen] = useState(true);
    const menuRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        setSeen(storage()?.getItem(SEEN_PREFIX + path) === "1");
    }, [path]);

    useEffect(() => {
        if (!menuOpen) return;
        const close = (e: MouseEvent) => {
            if (!menuRef.current?.contains(e.target as Node))
                setMenuOpen(false);
        };
        document.addEventListener("mousedown", close);
        return () => document.removeEventListener("mousedown", close);
    }, [menuOpen]);

    const start = useCallback(
        (mode: "page" | "common") => {
            setMenuOpen(false);
            const byRole = (s: TourStep) => !s.roles || s.roles.includes(role);
            const common = commonSteps(role).filter(byRole);
            if (mode === "common") {
                setSteps([
                    {
                        title: "Kenalan dengan Junso CRM",
                        body: "Panduan ini menunjukkan menu, pencarian, notifikasi, dan AI asisten yang ada di setiap halaman.",
                    },
                    ...common,
                ]);
                return;
            }
            const curated = (findTour(path)?.steps ?? []).filter(byRole);
            const firstTime = storage()?.getItem(COMMON_DONE) !== "1";
            setSteps([
                pageIntro(role, path),
                ...curated,
                ...autoSteps(curated),
                ...(firstTime ? common : common.slice(-1)),
            ]);
        },
        [path, role],
    );

    // Akun baru: penjelasan lengkap sekali. Akun lama: penjelasan versi baru sekali setelah diunggah ke hosting.
    useEffect(() => {
        if (autoGuideChecked || !guide) return;
        autoGuideChecked = true;
        if (session()?.getItem(TOUR_AUTOSTART)) return;
        const latest = LATEST_RELEASE;
        let tab: GuideTab | null = null;
        if (guide.welcome) {
            tab = "mulai";
            setGuideWelcome(true);
            markGuideSeen({ welcome: true, release: latest?.version });
        } else if (
            latest &&
            guide.release_seen !== latest.version &&
            releaseItemsFor(latest, role).length > 0
        ) {
            tab = "baru";
            markGuideSeen({ release: latest.version });
        }
        if (tab === null) return;
        setReleaseUnseen(false);
        const timer = window.setTimeout(() => setGuideTab(tab), 700);
        return () => window.clearTimeout(timer);
    }, [guide, role]);

    // Tur yang diminta dari kartu fitur berjalan setelah halaman tujuannya terbuka.
    useEffect(() => {
        const store = session();
        if (store?.getItem(TOUR_AUTOSTART) !== path) return;
        store.removeItem(TOUR_AUTOSTART);
        const timer = window.setTimeout(() => start("page"), 800);
        return () => window.clearTimeout(timer);
    }, [path, start]);

    const startPageTourAt = useCallback(
        (href: string) => {
            const target = href.split("?")[0];
            if (target === path) {
                window.setTimeout(() => start("page"), 250);
                return;
            }
            session()?.setItem(TOUR_AUTOSTART, target);
            router.visit(href);
        },
        [path, start],
    );

    const openGuide = useCallback((tab: GuideTab) => {
        setMenuOpen(false);
        setGuideWelcome(false);
        setReleaseUnseen(false);
        setGuideTab(tab);
    }, []);

    const finish = useCallback(() => {
        const store = storage();
        store?.setItem(SEEN_PREFIX + path, "1");
        store?.setItem(COMMON_DONE, "1");
        setSeen(true);
        setSteps(null);
    }, [path]);

    // Pindah halaman lewat tombol kembali browser menutup panduan.
    const startPath = useRef(path);
    useEffect(() => {
        if (steps === null) startPath.current = path;
        else if (path !== startPath.current) setSteps(null);
    }, [path, steps]);

    return (
        <div className="relative" ref={menuRef}>
            <button
                type="button"
                onClick={() => setMenuOpen((v) => !v)}
                data-tour="page-tour-button"
                aria-haspopup="menu"
                aria-expanded={menuOpen}
                aria-label="Panduan fitur halaman ini"
                title="Panduan fitur halaman ini"
                className="relative inline-flex h-10 items-center gap-1.5 rounded-lg px-2.5 text-[13.5px] font-medium text-text-secondary transition-colors duration-150 hover:bg-surface-muted hover:text-navy sm:h-9 sm:border sm:border-border-subtle sm:px-3"
            >
                <Compass className="h-4 w-4" />
                <span className="hidden lg:inline">Panduan</span>
                {(!seen || releaseUnseen) && (
                    <span className="absolute top-1.5 right-1.5 h-1.5 w-1.5 rounded-full bg-accent ring-2 ring-surface" />
                )}
            </button>
            {menuOpen && (
                <div
                    role="menu"
                    className="top-header-safe fixed inset-x-3 z-50 max-h-[calc(100dvh-6.5rem-env(safe-area-inset-top))] overflow-y-auto rounded-lg border border-border-subtle bg-surface p-1.5 shadow-lg sm:absolute sm:inset-x-auto sm:top-full sm:right-0 sm:mt-2 sm:w-72"
                >
                    <button
                        type="button"
                        role="menuitem"
                        onClick={() => openGuide("fitur")}
                        className="flex w-full items-start gap-2.5 rounded-lg px-3 py-2 text-left hover:bg-surface-muted"
                    >
                        <BookOpen className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                        <span className="flex flex-col">
                            <span className="text-[13px] font-semibold text-text-primary">
                                Pusat Panduan
                            </span>
                            <span className="text-[11px] text-text-muted">
                                Penjelasan semua fitur untuk akun Anda
                            </span>
                        </span>
                    </button>
                    <button
                        type="button"
                        role="menuitem"
                        onClick={() => openGuide("baru")}
                        className="flex w-full items-start gap-2.5 rounded-lg px-3 py-2 text-left hover:bg-surface-muted"
                    >
                        <span className="mt-1 h-2 w-2 shrink-0 rounded-full bg-accent ring-4 ring-accent/20" />
                        <span className="flex flex-col">
                            <span className="text-[13px] font-semibold text-text-primary">
                                Yang baru
                                {LATEST_RELEASE
                                    ? ` · versi ${LATEST_RELEASE.version}`
                                    : ""}
                            </span>
                            <span className="text-[11px] text-text-muted">
                                Fitur dan perbaikan di pembaruan terakhir
                            </span>
                        </span>
                    </button>
                    <div className="my-1 border-t border-border-subtle" />
                    {(path === "/tasks" || path.startsWith("/tasks/")) && (
                        <button
                            type="button"
                            role="menuitem"
                            onClick={() => {
                                setMenuOpen(false);
                                window.dispatchEvent(
                                    new CustomEvent(OPEN_NOT_GUIDE_EVENT),
                                );
                            }}
                            className="flex w-full items-start gap-2.5 rounded-lg px-3 py-2 text-left hover:bg-surface-muted"
                        >
                            <CircleHelp className="mt-0.5 h-4 w-4 shrink-0 text-navy" />
                            <span className="flex flex-col">
                                <span className="text-[13px] font-semibold text-text-primary">
                                    Panduan singkat NOT
                                </span>
                                <span className="text-[11px] text-text-muted">
                                    Chat NOT, link video, Note, dan Not Timeline
                                </span>
                            </span>
                        </button>
                    )}
                    <button
                        type="button"
                        role="menuitem"
                        onClick={() => start("page")}
                        className="flex w-full flex-col items-start rounded-lg px-3 py-2 text-left hover:bg-surface-muted"
                    >
                        <span className="text-[13px] font-semibold text-text-primary">
                            Panduan halaman ini
                        </span>
                        <span className="text-[11px] text-text-muted">
                            Langkah demi langkah, menyorot fitur asli di layar
                        </span>
                    </button>
                    <button
                        type="button"
                        role="menuitem"
                        onClick={() => start("common")}
                        className="flex w-full flex-col items-start rounded-lg px-3 py-2 text-left hover:bg-surface-muted"
                    >
                        <span className="text-[13px] font-semibold text-text-primary">
                            Menu dan tombol umum
                        </span>
                        <span className="text-[11px] text-text-muted">
                            Menu, pencarian, notifikasi, dan AI asisten
                        </span>
                    </button>
                </div>
            )}
            {steps &&
                createPortal(
                    <TourOverlay steps={steps} onClose={finish} />,
                    document.body,
                )}
            {guideTab && (
                <GuideCenter
                    tab={guideTab}
                    role={role}
                    roleLabel={user?.role_label ?? "Anda"}
                    userName={user?.name ?? ""}
                    welcome={guideWelcome}
                    onClose={() => setGuideTab(null)}
                    onStartCommonTour={() => {
                        setGuideTab(null);
                        window.setTimeout(() => start("common"), 200);
                    }}
                    onStartPageTour={startPageTourAt}
                />
            )}
        </div>
    );
}

function TourOverlay({
    steps,
    onClose,
}: {
    steps: RunStep[];
    onClose: () => void;
}) {
    const [index, setIndex] = useState(0);
    const [target, setTarget] = useState<HTMLElement | null>(null);
    const [rect, setRect] = useState<DOMRect | null>(null);
    const [searching, setSearching] = useState(true);
    const [viewport, setViewport] = useState({
        w: window.innerWidth,
        h: window.innerHeight,
    });
    const [cardH, setCardH] = useState(200);
    const direction = useRef<1 | -1>(1);
    const cardRef = useRef<HTMLDivElement>(null);
    const nextRef = useRef<HTMLButtonElement>(null);
    const step = steps[index];
    const hasTarget = Boolean(step.selector || step.text || step.el);

    const go = useCallback(
        (delta: 1 | -1) => {
            direction.current = delta;
            setIndex((i) => {
                const n = i + delta;
                if (n >= steps.length) {
                    onClose();
                    return i;
                }
                return Math.max(0, n);
            });
        },
        [steps.length, onClose],
    );

    // Cari elemen target. Bila belum muncul, tunggu sebentar, lalu lewati.
    useEffect(() => {
        setTarget(null);
        setRect(null);
        if (!hasTarget) {
            setSearching(false);
            return;
        }
        setSearching(true);
        let tries = 0;
        let timer = 0;
        const attempt = () => {
            const el = findTarget(step);
            if (el) {
                const r = el.getBoundingClientRect();
                if (r.top < 70 || r.bottom > window.innerHeight - 90) {
                    el.scrollIntoView({ block: "center", behavior: "smooth" });
                }
                setTarget(el);
                setSearching(false);
                return;
            }
            if (++tries > 10) {
                if (index === 0 && direction.current === -1)
                    setSearching(false);
                else go(direction.current);
                return;
            }
            timer = window.setTimeout(attempt, 150);
        };
        attempt();
        return () => window.clearTimeout(timer);
    }, [index, step, hasTarget, go]);

    // Ikuti posisi elemen saat halaman digulir atau ukurannya berubah.
    useEffect(() => {
        if (!target) return;
        let frame = 0;
        let last = "";
        const tick = () => {
            const r = target.getBoundingClientRect();
            const key = `${Math.round(r.left)},${Math.round(r.top)},${Math.round(r.width)},${Math.round(r.height)}`;
            if (key !== last) {
                last = key;
                setRect(r);
            }
            frame = requestAnimationFrame(tick);
        };
        tick();
        return () => cancelAnimationFrame(frame);
    }, [target]);

    useEffect(() => {
        const onResize = () =>
            setViewport({ w: window.innerWidth, h: window.innerHeight });
        window.addEventListener("resize", onResize);
        return () => window.removeEventListener("resize", onResize);
    }, []);

    // Langkah interaktif: lanjut setelah pengguna menekan elemen yang disorot.
    useEffect(() => {
        if (step.action !== "click" || !target) return;
        const onClick = (e: MouseEvent) => {
            if (target.contains(e.target as Node)) {
                window.setTimeout(() => go(1), 450);
            }
        };
        document.addEventListener("click", onClick, true);
        return () => document.removeEventListener("click", onClick, true);
    }, [step.action, target, go]);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === "Escape") onClose();
            else if (e.key === "ArrowRight" && step.action !== "click") go(1);
            else if (e.key === "ArrowLeft") go(-1);
        };
        window.addEventListener("keydown", onKey);
        return () => window.removeEventListener("keydown", onKey);
    }, [go, onClose, step.action]);

    useLayoutEffect(() => {
        if (cardRef.current) setCardH(cardRef.current.offsetHeight);
        nextRef.current?.focus({ preventScroll: true });
    }, [index, searching, rect !== null]);

    const hole = rect
        ? {
              x: Math.max(4, rect.left - PAD),
              y: Math.max(4, rect.top - PAD),
              w: Math.min(viewport.w - 8, rect.width + PAD * 2),
              h: Math.min(viewport.h - 8, rect.height + PAD * 2),
          }
        : null;

    const mobile = viewport.w < 640;
    const cardStyle = useMemo((): React.CSSProperties => {
        const width = Math.min(360, viewport.w - 24);
        if (!hole) {
            return mobile
                ? {
                      left: 12,
                      right: 12,
                      bottom: "max(12px, env(safe-area-inset-bottom))",
                  }
                : {
                      width,
                      left: (viewport.w - width) / 2,
                      top: Math.max(24, (viewport.h - cardH) / 2),
                  };
        }
        if (mobile) {
            const lower = hole.y + hole.h / 2 > viewport.h * 0.5;
            return lower
                ? {
                      left: 12,
                      right: 12,
                      top: "max(12px, env(safe-area-inset-top))",
                  }
                : {
                      left: 12,
                      right: 12,
                      bottom: "max(12px, env(safe-area-inset-bottom))",
                  };
        }
        const left = Math.min(
            Math.max(12, hole.x + hole.w / 2 - width / 2),
            viewport.w - width - 12,
        );
        if (hole.y + hole.h + 12 + cardH < viewport.h - 12)
            return { width, left, top: hole.y + hole.h + 12 };
        if (hole.y - 12 - cardH > 12)
            return { width, left, top: hole.y - 12 - cardH };
        if (hole.x + hole.w + 12 + width < viewport.w - 12) {
            return {
                width,
                left: hole.x + hole.w + 12,
                top: Math.max(12, Math.min(hole.y, viewport.h - cardH - 12)),
            };
        }
        if (hole.x - 12 - width > 12) {
            return {
                width,
                left: hole.x - 12 - width,
                top: Math.max(12, Math.min(hole.y, viewport.h - cardH - 12)),
            };
        }
        return { width, left, bottom: 12 };
    }, [
        hole?.x,
        hole?.y,
        hole?.w,
        hole?.h,
        viewport.w,
        viewport.h,
        cardH,
        mobile,
    ]);

    const isClick = step.action === "click" && target !== null;
    const last = index === steps.length - 1;
    const block = "pointer-events-auto absolute bg-transparent";

    return (
        <div className="fixed inset-0 z-[1000]" aria-live="polite">
            <svg
                className="pointer-events-none absolute inset-0 h-full w-full"
                aria-hidden="true"
            >
                <defs>
                    <mask id="junso-tour-mask">
                        <rect width="100%" height="100%" fill="white" />
                        {hole && (
                            <rect
                                x={hole.x}
                                y={hole.y}
                                width={hole.w}
                                height={hole.h}
                                rx={12}
                                fill="black"
                            />
                        )}
                    </mask>
                </defs>
                <rect
                    width="100%"
                    height="100%"
                    fill="rgba(11,17,32,0.62)"
                    mask="url(#junso-tour-mask)"
                />
            </svg>

            {/* Penahan klik di luar elemen yang disorot. */}
            {hole ? (
                <>
                    <div
                        className={block}
                        style={{
                            left: 0,
                            top: 0,
                            width: "100%",
                            height: hole.y,
                        }}
                    />
                    <div
                        className={block}
                        style={{
                            left: 0,
                            top: hole.y + hole.h,
                            width: "100%",
                            bottom: 0,
                        }}
                    />
                    <div
                        className={block}
                        style={{
                            left: 0,
                            top: hole.y,
                            width: hole.x,
                            height: hole.h,
                        }}
                    />
                    <div
                        className={block}
                        style={{
                            left: hole.x + hole.w,
                            top: hole.y,
                            right: 0,
                            height: hole.h,
                        }}
                    />
                    {!isClick && (
                        <div
                            className={block}
                            style={{
                                left: hole.x,
                                top: hole.y,
                                width: hole.w,
                                height: hole.h,
                            }}
                        />
                    )}
                    <div
                        className={`pointer-events-none absolute rounded-xl ring-2 ring-offset-2 ring-offset-transparent transition-all duration-200 ${
                            isClick
                                ? "animate-pulse ring-amber-400"
                                : "ring-white"
                        }`}
                        style={{
                            left: hole.x,
                            top: hole.y,
                            width: hole.w,
                            height: hole.h,
                        }}
                    />
                </>
            ) : (
                <div className={`${block} inset-0`} />
            )}

            <div
                ref={cardRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby="junso-tour-title"
                className="pointer-events-auto absolute max-h-[calc(100dvh-24px)] overflow-y-auto rounded-[10px] border border-border-subtle bg-surface p-5 shadow-xl transition-[top,left,bottom] duration-150"
                style={cardStyle}
            >
                <div className="mb-2 flex items-center justify-between gap-2">
                    <span className="text-[11px] font-semibold tracking-wide text-text-muted uppercase">
                        Langkah {index + 1} dari {steps.length}
                    </span>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup panduan"
                        className="rounded-lg p-1 text-text-muted hover:bg-surface-muted hover:text-text-primary"
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
                <div className="mb-3 h-1 overflow-hidden rounded-full bg-surface-muted">
                    <div
                        className="h-full rounded-full bg-navy transition-all duration-300"
                        style={{
                            width: `${((index + 1) / steps.length) * 100}%`,
                        }}
                    />
                </div>
                <h2
                    id="junso-tour-title"
                    className="text-[15px] font-semibold text-text-primary"
                >
                    {step.title}
                </h2>
                <p className="mt-1 text-[13px] leading-relaxed text-text-muted">
                    {searching && hasTarget
                        ? "Mencari bagian ini di layar..."
                        : step.body}
                </p>
                {isClick && (
                    <p className="mt-2 inline-flex items-center gap-1.5 rounded-lg bg-amber-50 px-2 py-1 text-[12px] font-medium text-amber-800">
                        <MousePointerClick className="h-3.5 w-3.5" /> Klik
                        bagian yang disorot untuk lanjut
                    </p>
                )}
                <div className="mt-4 flex items-center justify-between gap-2">
                    <button
                        type="button"
                        onClick={() => go(-1)}
                        disabled={index === 0}
                        className="inline-flex h-10 items-center gap-1 rounded-lg px-3 text-[13.5px] font-medium text-text-secondary transition-colors duration-150 hover:bg-surface-muted disabled:opacity-40 sm:h-9"
                    >
                        <ChevronLeft className="h-4 w-4" /> Kembali
                    </button>
                    <button
                        ref={nextRef}
                        type="button"
                        onClick={() => go(1)}
                        className="inline-flex h-10 items-center gap-1 rounded-lg bg-navy px-3.5 text-[13.5px] font-medium text-white transition-colors duration-150 hover:bg-navy-hover sm:h-9"
                    >
                        {isClick
                            ? "Lewati langkah ini"
                            : last
                              ? "Selesai"
                              : "Lanjut"}
                        {!last && !isClick && (
                            <ChevronRight className="h-4 w-4" />
                        )}
                    </button>
                </div>
            </div>
        </div>
    );
}
